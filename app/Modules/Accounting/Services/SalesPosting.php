<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Support\Format;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use stdClass;
use Throwable;

/**
 * Sales to the books, automatically (A3a) — **the one door** for the vouchers the system makes from sales documents. Assumption 5 ("an invoice posts
 * nothing") ends here for the accounts, once a company switches automatic posting on (PostingRules::start); stock still moves only by its own documents.
 *
 *  - an **issued invoice** dated on or after the start becomes a **sales voucher** under the invoice's own number and date, at its branch: the customer debited
 *    with the grand total; each line's taxable value credited to its sales account (PostingRules: item, group, company); CGST / SGST / IGST credited to the
 *    output GST accounts; the round-off either way. The customer's line raises no bill — the invoice already has its bill (A2, BillBook::syncInvoice);
 *  - an **approved sales return** (credit note) dated on or after the start becomes a **credit note voucher** under the return's number: sales returns (or
 *    sales) and output GST debited, the customer credited — that line is marked `source`, because the return sets itself against its invoice's bill (A2);
 *  - a **cancelled invoice** whose sales voucher is in the books gets an automatic **reversal** dated the day it is cancelled (not before the voucher), and
 *    the voucher is marked reversed when that is posted; a sales voucher not yet in the books is withdrawn instead.
 *
 * Each is made **once**: the document's row is locked first, then a locking read of a voucher with the same source, and `unique(source_type, source_id,
 * source_event)` is the backstop. Nothing is made while something stands in the way — no rule for an account, no financial year for the date, a book lock,
 * an account not usable or frozen, figures that do not add up: the document then waits (`waiting()` says why) and the sweep (`accounts:auto-post`) tries
 * again. A voucher made is approved already (the document was) and is posted by VoucherPoster like any other — a failure there stays on the voucher and is
 * retried by `accounts:post-vouchers`.
 */
final class SalesPosting
{
    public const INVOICE = 'sales_invoice';

    public const RETURN = 'sales_return';

    public function __construct(
        private readonly PostingRules $rules,
        private readonly VoucherService $vouchers,
        private readonly VoucherPoster $poster,
        private readonly FinancialYears $years,
    ) {}

    /** Put an issued invoice in the books (once). The voucher, or null when it is not to be posted or cannot be yet (see `plan()`). */
    public function postInvoice(int $invoiceId): ?Voucher
    {
        $voucher = DB::transaction(function () use ($invoiceId) {
            $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->whereNull('deleted_at')->lockForUpdate()->first();

            if ($invoice === null || $invoice->status !== 'issued' || ! $this->due((int) $invoice->company_id, (string) $invoice->invoice_date)) {
                return null;
            }

            if (($made = $this->madeFor(self::INVOICE, $invoiceId, 'post', lock: true)) !== null) {
                return $made;
            }

            $plan = $this->invoicePlan($invoice);

            return $plan['problems'] === [] ? $this->vouchers->createAutomatic($plan['header'], $plan['lines'], $plan['approved_by'], $plan['made_by']) : null;
        }, 3);

        return $this->postNow($voucher);
    }

    /** Put an approved sales return in the books as a credit note (once). */
    public function postReturn(int $returnId): ?Voucher
    {
        $voucher = DB::transaction(function () use ($returnId) {
            $return = DB::table('sales_returns')->where('id', $returnId)->whereNull('deleted_at')->lockForUpdate()->first();

            if ($return === null || $return->approval_status !== 'approved' || ! $this->due((int) $return->company_id, (string) $return->return_date)) {
                return null;
            }

            if (($made = $this->madeFor(self::RETURN, $returnId, 'post', lock: true)) !== null) {
                return $made;
            }

            $plan = $this->returnPlan($return);

            return $plan['problems'] === [] ? $this->vouchers->createAutomatic($plan['header'], $plan['lines'], $plan['approved_by'], $plan['made_by']) : null;
        }, 3);

        return $this->postNow($voucher);
    }

    /**
     * A cancelled invoice: reverse its sales voucher (once), or withdraw it while it is not in the books. The reversal, or null when there is nothing to do
     * or it cannot be made yet.
     */
    public function cancelInvoice(int $invoiceId): ?Voucher
    {
        $reversal = DB::transaction(function () use ($invoiceId) {
            $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->whereNull('deleted_at')->lockForUpdate()->first();

            if ($invoice === null || $invoice->status !== 'cancelled') {
                return null;
            }

            $original = $this->madeFor(self::INVOICE, $invoiceId, 'post', lock: true);

            if ($original === null || $original->isCancelled()) {
                return null;   // never posted: nothing to put right
            }

            if (($made = $this->madeFor(self::INVOICE, $invoiceId, 'cancel', lock: true)) !== null) {
                return $made;
            }

            if (! $original->isPosted()) {
                $this->vouchers->withdrawAutomatic($original, "Invoice {$invoice->invoice_number} was cancelled before it reached the books.", $invoice->updated_by === null ? null : (int) $invoice->updated_by);

                return null;
            }

            $plan = $this->reversalPlan($invoice, $original);

            return $plan['problems'] === [] ? $this->vouchers->createAutomatic($plan['header'], $plan['lines'], $plan['approved_by'], $plan['made_by']) : null;
        }, 3);

        return $this->postNow($reversal);
    }

    /**
     * What posting a document would write, or why it cannot be posted yet; null when it is not to be posted at all (not issued / approved, posting off, dated
     * before the start, nothing to post). For the screen's "waiting" list and the tests; writes nothing.
     *
     * @return array{header: array<string, mixed>, lines: list<array{ledger_id: int, debit: string, credit: string, narration: string|null, bill_mode?: string|null}>, problems: list<string>, approved_by: int|null, made_by: int|null}|null
     */
    public function plan(string $source, int $id): ?array
    {
        if ($source === self::RETURN) {
            $return = DB::table('sales_returns')->where('id', $id)->whereNull('deleted_at')->first();

            return $return === null || $return->approval_status !== 'approved' || ! $this->due((int) $return->company_id, (string) $return->return_date) ? null : $this->returnPlan($return);
        }

        $invoice = DB::table('sales_invoices')->where('id', $id)->whereNull('deleted_at')->first();

        if ($invoice === null || ! $this->due((int) $invoice->company_id, (string) $invoice->invoice_date)) {
            return null;
        }

        if ($invoice->status === 'cancelled') {
            $original = $this->madeFor(self::INVOICE, $id, 'post');

            return $original === null || ! $original->isPosted() || $original->reversed_at !== null ? null : $this->reversalPlan($invoice, $original);
        }

        return $invoice->status === 'issued' ? $this->invoicePlan($invoice) : null;
    }

    /**
     * The sweep: every document that should be in the books and is not — issued invoices, approved returns, cancelled invoices whose voucher is still in the
     * books. Each is made once however often this runs.
     *
     * @return array{invoices: int, returns: int, reversals: int, waiting: int}
     */
    public function sweep(?int $companyId = null): array
    {
        $done = ['invoices' => 0, 'returns' => 0, 'reversals' => 0, 'waiting' => 0];
        $setups = DB::table('posting_setups')->whereNotNull('auto_post_from')->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))->get(['company_id', 'auto_post_from']);

        foreach ($setups as $setup) {
            foreach ($this->missing((int) $setup->company_id, null, 2000) as $row) {
                try {
                    $made = match ($row->kind) {
                        'invoice' => $this->postInvoice((int) $row->id),
                        'return' => $this->postReturn((int) $row->id),
                        default => $this->cancelInvoice((int) $row->id),
                    };
                } catch (Throwable $e) {
                    Log::warning('A sales document could not be put in the books; it stays waiting.', ['kind' => $row->kind, 'id' => $row->id, 'error' => $e->getMessage()]);
                    $made = null;
                }

                $made === null ? $done['waiting']++ : $done[$row->kind === 'invoice' ? 'invoices' : ($row->kind === 'return' ? 'returns' : 'reversals')]++;
            }
        }

        return $done;
    }

    /**
     * What should be in the books and is not, with why — for the Automatic posting screen: documents with no voucher yet (and the reason worked out now), and
     * automatic vouchers made but not posted (the poster's reason). At the branches given (null = all).
     *
     * @param  list<int>|null  $locationIds
     * @return Collection<int, stdClass> kind (invoice | return | cancel | unposted), id, number, on_date, party, amount, voucher_id, reason
     */
    public function waiting(int $companyId, ?array $locationIds, int $limit = 100): Collection
    {
        $rows = $this->missing($companyId, $locationIds, $limit)->map(function (stdClass $row) {
            $plan = $this->plan($row->kind === 'return' ? self::RETURN : self::INVOICE, (int) $row->id);
            $row->voucher_id = null;
            $row->reason = $plan === null ? 'Nothing to post.' : ($plan['problems'] === [] ? 'Ready: it is posted at the next run (within 15 minutes), or press Post now.' : implode(' ', $plan['problems']));

            return $row;
        });

        $unposted = DB::table('vouchers')->where('company_id', $companyId)->where('origin', Voucher::AUTOMATIC)->where('approval_status', 'approved')
            ->whereNull('posted_at')->whereNull('cancelled_at')->whereNull('deleted_at')
            ->when($locationIds !== null, fn ($q) => $q->whereIn('location_id', $locationIds === [] ? [0] : $locationIds))
            ->orderBy('voucher_date')->orderBy('id')->limit($limit)
            ->get(['id', 'voucher_number', 'voucher_date', 'total_amount', 'post_error', 'source_type', 'source_id'])
            ->map(fn (stdClass $v) => (object) [
                'kind' => 'unposted', 'id' => (int) $v->source_id, 'number' => $v->voucher_number, 'on_date' => $v->voucher_date, 'party' => '', 'amount' => (string) $v->total_amount,
                'voucher_id' => (int) $v->id, 'reason' => 'Made, not in the books yet: '.($v->post_error ?? 'it is posted at the next run.'),
            ]);

        return $rows->concat($unposted)->values();
    }

    /** The voucher already made from a document for an event (post | cancel), if any. */
    public function madeFor(string $source, int $id, string $event, bool $lock = false): ?Voucher
    {
        return Voucher::withoutGlobalScopes(Tenancy::SCOPES)->where('source_type', $source)->where('source_id', $id)->where('source_event', $event)
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    /** Is automatic posting on for the company, and the document dated from its start? */
    private function due(int $companyId, string $date): bool
    {
        $start = $this->rules->start($companyId);

        return $start !== null && substr($date, 0, 10) >= $start;
    }

    /**
     * Documents with no voucher for what happened to them: issued invoices (no `post`), approved returns (no `post`), cancelled invoices whose sales voucher is
     * posted and not reversed (no `cancel`). Oldest first.
     *
     * @param  list<int>|null  $locationIds
     * @return Collection<int, stdClass> kind, id, number, on_date, party, amount
     */
    private function missing(int $companyId, ?array $locationIds, int $limit): Collection
    {
        $start = $this->rules->start($companyId);

        if ($start === null) {
            return collect();
        }

        $at = fn ($q, string $column) => $locationIds === null ? $q : $q->whereIn($column, $locationIds === [] ? [0] : $locationIds);
        $without = fn (string $source, string $event, string $idColumn) => fn ($q) => $q->from('vouchers')->where('vouchers.source_type', $source)
            ->where('vouchers.source_event', $event)->whereColumn('vouchers.source_id', $idColumn);

        $invoices = $at(DB::table('sales_invoices as i'), 'i.location_id')->where('i.company_id', $companyId)->whereNull('i.deleted_at')->where('i.status', 'issued')
            ->where('i.invoice_date', '>=', $start)->whereNotExists($without(self::INVOICE, 'post', 'i.id'))
            ->orderBy('i.invoice_date')->orderBy('i.id')->limit($limit)
            ->get(['i.id', 'i.invoice_number as number', 'i.invoice_date as on_date', 'i.party_name as party', 'i.grand_total as amount'])
            ->each(fn (stdClass $r) => $r->kind = 'invoice');

        $returns = $at(DB::table('sales_returns as r'), 'r.location_id')->where('r.company_id', $companyId)->whereNull('r.deleted_at')->where('r.approval_status', 'approved')
            ->where('r.return_date', '>=', $start)->whereNotExists($without(self::RETURN, 'post', 'r.id'))
            ->orderBy('r.return_date')->orderBy('r.id')->limit($limit)
            ->get(['r.id', 'r.return_number as number', 'r.return_date as on_date', 'r.party_name as party', 'r.grand_total as amount'])
            ->each(fn (stdClass $r) => $r->kind = 'return');

        $cancelled = $at(DB::table('sales_invoices as i'), 'i.location_id')->where('i.company_id', $companyId)->whereNull('i.deleted_at')->where('i.status', 'cancelled')
            ->whereExists(fn ($q) => $q->from('vouchers')->where('vouchers.source_type', self::INVOICE)->where('vouchers.source_event', 'post')->whereColumn('vouchers.source_id', 'i.id')
                ->whereNotNull('vouchers.posted_at')->whereNull('vouchers.reversed_at'))
            ->whereNotExists($without(self::INVOICE, 'cancel', 'i.id'))
            ->orderBy('i.id')->limit($limit)
            ->get(['i.id', 'i.invoice_number as number', 'i.cancelled_at as on_date', 'i.party_name as party', 'i.grand_total as amount'])
            ->each(fn (stdClass $r) => $r->kind = 'cancel');

        return $invoices->concat($returns)->concat($cancelled)->values();
    }

    /**
     * @return array{header: array<string, mixed>, lines: list<array{ledger_id: int, debit: string, credit: string, narration: string|null, bill_mode?: string|null}>, problems: list<string>, approved_by: int|null, made_by: int|null}
     */
    private function invoicePlan(stdClass $invoice): array
    {
        $companyId = (int) $invoice->company_id;
        $items = DB::table('sales_invoice_items')->where('sales_invoice_id', $invoice->id)->whereNull('deleted_at')->orderBy('line_no')->get(['item_id', 'item_name', 'taxable_amount']);
        [$lines, $problems] = $this->documentLines($companyId, $invoice, $items, 'sales', 'credit');

        array_unshift($lines, ['ledger_id' => (int) $invoice->customer_ledger_id, 'debit' => (string) $invoice->grand_total, 'credit' => '0.00', 'narration' => null, 'bill_mode' => null]);

        $approvedBy = DB::table('sales_orders')->where('id', $invoice->sales_order_id)->value('approved_by');

        return $this->finish($companyId, [
            'company_id' => $companyId, 'location_id' => (int) $invoice->location_id, 'voucher_type' => VoucherType::Sales, 'voucher_number' => (string) $invoice->invoice_number,
            'voucher_date' => substr((string) $invoice->invoice_date, 0, 10), 'reference_no' => $invoice->customer_po_number, 'reference_date' => $invoice->customer_po_date,
            'narration' => "Sales invoice {$invoice->invoice_number} – {$invoice->party_name}", 'source_type' => self::INVOICE, 'source_id' => (int) $invoice->id, 'source_event' => 'post',
        ], $lines, $problems, $approvedBy === null ? null : (int) $approvedBy, $invoice->created_by === null ? null : (int) $invoice->created_by);
    }

    /**
     * @return array{header: array<string, mixed>, lines: list<array{ledger_id: int, debit: string, credit: string, narration: string|null, bill_mode?: string|null}>, problems: list<string>, approved_by: int|null, made_by: int|null}
     */
    private function returnPlan(stdClass $return): array
    {
        $companyId = (int) $return->company_id;
        $items = DB::table('sales_return_items')->where('sales_return_id', $return->id)->whereNull('deleted_at')->orderBy('line_no')->get(['item_id', 'item_name', 'taxable_amount']);
        [$lines, $problems] = $this->documentLines($companyId, $return, $items, 'sales_return', 'debit');

        // the customer is credited; the return sets itself against its invoice's bill (A2), so this line does nothing to bills
        $lines[] = ['ledger_id' => (int) $return->customer_ledger_id, 'debit' => '0.00', 'credit' => (string) $return->grand_total, 'narration' => null, 'bill_mode' => 'source'];
        $invoice = DB::table('sales_invoices')->where('id', $return->sales_invoice_id)->value('invoice_number');

        return $this->finish($companyId, [
            'company_id' => $companyId, 'location_id' => (int) $return->location_id, 'voucher_type' => VoucherType::CreditNote, 'voucher_number' => (string) $return->return_number,
            'voucher_date' => substr((string) $return->return_date, 0, 10), 'reference_no' => $invoice, 'reference_date' => null,
            'narration' => ($return->return_type === 'credit_note' ? 'Credit note ' : 'Sales return ')."{$return->return_number} against {$invoice} – {$return->party_name}",
            'source_type' => self::RETURN, 'source_id' => (int) $return->id, 'source_event' => 'post',
        ], $lines, $problems, $return->approved_by === null ? null : (int) $return->approved_by, $return->created_by === null ? null : (int) $return->created_by);
    }

    /**
     * The reversal of a posted sales voucher: every line on the other side, dated the day the invoice was cancelled (not before the voucher's own date).
     *
     * @return array{header: array<string, mixed>, lines: list<array{ledger_id: int, debit: string, credit: string, narration: string|null, bill_mode?: string|null}>, problems: list<string>, approved_by: int|null, made_by: int|null}
     */
    private function reversalPlan(stdClass $invoice, Voucher $original): array
    {
        $companyId = (int) $invoice->company_id;
        $date = max($original->voucher_date->toDateString(), substr((string) ($invoice->cancelled_at ?? now()), 0, 10));
        $lines = DB::table('voucher_lines')->where('voucher_id', $original->getKey())->whereNull('deleted_at')->orderBy('line_no')->get(['ledger_id', 'debit', 'credit', 'narration'])
            ->map(fn (stdClass $l) => ['ledger_id' => (int) $l->ledger_id, 'debit' => (string) $l->credit, 'credit' => (string) $l->debit, 'narration' => $l->narration, 'bill_mode' => null])->all();
        $by = $invoice->updated_by === null ? null : (int) $invoice->updated_by;

        return $this->finish($companyId, [
            'company_id' => $companyId, 'location_id' => (int) $original->location_id, 'voucher_type' => VoucherType::Sales, 'voucher_number' => mb_substr($original->voucher_number.'-REV', 0, 40),
            'voucher_date' => $date, 'reference_no' => $original->voucher_number, 'reference_date' => $original->voucher_date->toDateString(),
            'narration' => "Reversal of {$original->voucher_number}: invoice {$invoice->invoice_number} was cancelled".($invoice->cancel_reason ? " ({$invoice->cancel_reason})" : ''),
            'source_type' => self::INVOICE, 'source_id' => (int) $invoice->id, 'source_event' => 'cancel', 'reverses_voucher_id' => (int) $original->getKey(),
        ], $lines, [], $by, $by);
    }

    /**
     * The lines of an invoice or a return except the customer's: each line's taxable value to its account (`$rule`, a return falling back to sales), the
     * output GST, the round-off — on `$side` (credit for an invoice, debit for a return; the round-off goes with the grand total's sign).
     *
     * @param  Collection<int, stdClass>  $items
     * @return array{0: list<array{ledger_id: int, debit: string, credit: string, narration: string|null, bill_mode: string|null}>, 1: list<string>}
     */
    private function documentLines(int $companyId, stdClass $document, Collection $items, string $rule, string $side): array
    {
        $resolve = $this->rules->resolver($companyId);
        $problems = [];
        $byLedger = [];
        $missing = [];

        foreach ($items as $item) {
            $itemId = $item->item_id === null ? null : (int) $item->item_id;
            $ledger = $resolve($rule, $itemId) ?? ($rule === 'sales_return' ? $resolve('sales', $itemId) : null);

            if ($ledger === null) {
                $missing[] = (string) $item->item_name;

                continue;
            }

            $byLedger[$ledger] = bcadd($byLedger[$ledger] ?? '0.00', (string) $item->taxable_amount, 2);
        }

        if ($items->isEmpty()) {
            $problems[] = 'It has no lines.';
        }

        if ($missing !== []) {
            $problems[] = 'No sales account is set for '.implode(', ', array_slice(array_unique($missing), 0, 5)).(count(array_unique($missing)) > 5 ? ' and others' : '').': set one on Automatic posting.';
        }

        // the header's taxable total is what the document says; a paisa of rounding between it and the lines goes to the largest account
        $sum = array_reduce($byLedger, fn (string $c, string $a) => bcadd($c, $a, 2), '0.00');
        $gap = bcsub((string) $document->taxable_total, $sum, 2);

        if ($byLedger !== [] && bccomp($gap, '0', 2) !== 0 && $missing === []) {
            arsort($byLedger, SORT_NUMERIC);
            $largest = (int) array_key_first($byLedger);
            $byLedger[$largest] = bcadd($byLedger[$largest], $gap, 2);
        }

        $amount = fn (int $ledger, string $value, string $on, ?string $note = null) => ['ledger_id' => $ledger, 'debit' => $on === 'debit' ? $value : '0.00', 'credit' => $on === 'credit' ? $value : '0.00', 'narration' => $note, 'bill_mode' => null];
        $lines = [];

        foreach ($byLedger as $ledger => $value) {
            bccomp($value, '0', 2) !== 0 && $lines[] = $amount((int) $ledger, $value, $side);
        }

        foreach (['cgst_total' => 'output_cgst', 'sgst_total' => 'output_sgst', 'igst_total' => 'output_igst'] as $column => $taxRule) {
            if (bccomp((string) $document->{$column}, '0', 2) === 0) {
                continue;
            }

            $ledger = $resolve($taxRule, null);
            $ledger === null
                ? $problems[] = 'No '.PostingRules::RULES[$taxRule]['label'].' account is set: set one on Automatic posting.'
                : $lines[] = $amount($ledger, (string) $document->{$column}, $side);
        }

        $round = (string) $document->round_off;

        if (bccomp($round, '0', 2) !== 0) {
            $ledger = $resolve('round_off', null);
            $other = $side === 'credit' ? 'debit' : 'credit';
            $ledger === null
                ? $problems[] = 'No round-off account is set: set one on Automatic posting.'
                : $lines[] = bccomp($round, '0', 2) > 0 ? $amount($ledger, $round, $side) : $amount($ledger, bcmul($round, '-1', 2), $other);
        }

        return [$lines, $problems];
    }

    /**
     * The checks every automatic voucher passes before it is made: something to post, the lines balance, a financial year for the date, the books open at the
     * branch on that day, every account usable and not frozen.
     *
     * @param  array<string, mixed>  $header
     * @param  list<array{ledger_id: int, debit: string, credit: string, narration: string|null, bill_mode?: string|null}>  $lines
     * @param  list<string>  $problems
     * @return array{header: array<string, mixed>, lines: list<array{ledger_id: int, debit: string, credit: string, narration: string|null, bill_mode?: string|null}>, problems: list<string>, approved_by: int|null, made_by: int|null}
     */
    private function finish(int $companyId, array $header, array $lines, array $problems, ?int $approvedBy, ?int $madeBy): array
    {
        $debit = array_reduce($lines, fn (string $c, array $l) => bcadd($c, $l['debit'], 2), '0.00');
        $credit = array_reduce($lines, fn (string $c, array $l) => bcadd($c, $l['credit'], 2), '0.00');

        if ($problems === [] && bccomp($debit, '0', 2) <= 0) {
            $problems[] = 'There is nothing to post: its total is nothing.';
        } elseif ($problems === [] && bccomp($debit, $credit, 2) !== 0) {
            $problems[] = 'Its figures do not add up (debits '.Format::number($debit, 2).', credits '.Format::number($credit, 2).'), so it was not posted.';
        }

        $year = $this->years->containing($companyId, (string) $header['voucher_date']);
        $header['financial_year_id'] = $year === null ? 0 : (int) $year->getKey();

        if ($year === null) {
            $problems[] = 'No financial year is open for '.date('d-m-Y', (int) strtotime((string) $header['voucher_date'])).': open it on Books and controls.';
        } elseif ($problems === []) {
            $probe = (new Voucher)->forceFill(['company_id' => $companyId, 'location_id' => $header['location_id'], 'voucher_date' => $header['voucher_date'], 'financial_year_id' => $header['financial_year_id']]);
            $problem = $this->vouchers->problemWithBooks($probe, array_values(array_unique(array_map(fn (array $l) => $l['ledger_id'], $lines))));
            $problem === null || $problems[] = $problem;
        }

        return ['header' => $header, 'lines' => $lines, 'problems' => $problems, 'approved_by' => $approvedBy, 'made_by' => $madeBy];
    }

    /** Post a voucher just made (after its transaction): a failure stays on the voucher and the retry command takes it again. */
    private function postNow(?Voucher $voucher): ?Voucher
    {
        if ($voucher === null) {
            return null;
        }

        try {
            $this->poster->post((int) $voucher->getKey());
        } catch (Throwable) {
            // the reason is on the voucher (post_error); accounts:post-vouchers tries again
        }

        return $voucher->fresh();
    }
}
