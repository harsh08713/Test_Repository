<?php

namespace App\Modules\Accounting\Services;

use App\Models\User;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Models\BillAllocation;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Models\VoucherLine;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Support\Format;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Bills and the money set against them (A2) — **the one door** for both: nothing else inserts a `Bill` or a `BillAllocation`.
 *
 * Where bills come from:
 *  - an **issued sales invoice** dated on or after the day the books begin is a receivable bill of its customer, made once (`syncInvoice`: when the invoice is
 *    made, and by the sweep `accounts:sync-bills`); when the invoice is cancelled its bill is cancelled and whatever was set against it goes back on account;
 *  - a **voucher line** that charges a party (a customer debited, a supplier credited) and says *new bill* becomes a bill when the voucher is posted
 *    (`applyPosting`, inside the poster's transaction): a purchase bill booked by journal, an opening bill, a debit to a customer.
 *
 * Where the money comes from, when a voucher is posted: a line that pays (a customer credited, a supplier debited) is set against the bills it **named**, or
 * against the party's **oldest** bills first (the default for a receipt or a payment), or left **on account** (the default for a journal or opening balances).
 * An approved **sales return** is set against its invoice's bill (`applyReturn`). Later a person may set money on account against bills (`settle`,
 * `settleOldestFirst`) or undo a settlement (`undo`) — the books never change, only which bill the money is against.
 *
 * Every write takes the **party's ledger row lock** first (all of a voucher's parties, in id order), then reads with locking reads; amounts named by vouchers
 * that wait for approval are reserved (`Outstanding::reserved`), so a bill is never settled beyond what is due. Allocations are append-only: undoing one adds
 * the negative row (`unique(undoes_id)`), and system-made rows carry an `entry_key` unique per company.
 */
final class BillBook
{
    public function __construct(
        private readonly Outstanding $figures,
        private readonly FinancialYears $years,
        private readonly TenantContext $tenant,
    ) {}

    /** Does a line on a ledger of this type, on this side, raise a bill (`charge`) or pay one (`pay`)? Null: the ledger keeps no bills. */
    public static function roleOf(string $ledgerType, bool $isDebit): ?string
    {
        return match ($ledgerType) {
            'customer' => $isDebit ? 'charge' : 'pay',
            'supplier' => $isDebit ? 'pay' : 'charge',
            default => null,
        };
    }

    /**
     * What a stored mode means for a line of this voucher: a charge is a new bill or nothing; a payment is named / oldest / on account (default by kind), or
     * `source` — an automatic credit note's line, whose return sets itself against its invoice's bill (applyReturn), so the line does nothing to bills and is
     * never money on account (A3a).
     */
    public static function modeFor(VoucherType $type, string $role, ?string $stored): ?string
    {
        if ($role === 'charge') {
            return $stored === 'new' ? 'new' : null;
        }

        if ($stored === 'source') {
            return 'source';
        }

        if (in_array($stored, ['named', 'oldest', 'on_account'], true)) {
            return $stored;
        }

        return in_array($type, [VoucherType::Payment, VoucherType::Receipt], true) ? 'oldest' : 'on_account';
    }

    public static function sideForType(string $ledgerType): ?string
    {
        return match ($ledgerType) {
            'customer' => Bill::RECEIVABLE,
            'supplier' => Bill::PAYABLE,
            default => null,
        };
    }

    // ---- invoices and credit notes ----------------------------------------------------------------------------------

    /** Make (or cancel) the bill of a sales invoice — once, whatever asks. Nothing for an invoice dated before the books begin, or with no books at all. */
    public function syncInvoice(int $invoiceId): ?Bill
    {
        $invoice = DB::table('sales_invoices')->where('id', $invoiceId)->whereNull('deleted_at')
            ->first(['id', 'company_id', 'location_id', 'customer_ledger_id', 'assigned_to', 'invoice_number', 'invoice_date', 'due_date', 'grand_total', 'status', 'cancel_reason']);

        if ($invoice === null) {
            return null;
        }

        $start = $this->years->booksStart((int) $invoice->company_id);

        if ($start === null || (string) $invoice->invoice_date < $start) {
            return null;
        }

        return DB::transaction(function () use ($invoice) {
            $this->lockParties([(int) $invoice->customer_ledger_id]);
            $bill = Bill::withoutGlobalScopes(Tenancy::SCOPES)->where('sales_invoice_id', $invoice->id)->lockForUpdate()->first();

            if ($invoice->status === 'cancelled') {
                if ($bill !== null && ! $bill->isCancelled()) {
                    $this->cancelLocked($bill, mb_substr("Invoice {$invoice->invoice_number} was cancelled".($invoice->cancel_reason ? ": {$invoice->cancel_reason}" : ''), 0, 500), null);
                }

                return $bill?->fresh();
            }

            if ($bill !== null || bccomp((string) $invoice->grand_total, '0', 2) <= 0) {
                return $bill;
            }

            $bill = new Bill;
            $bill->forceFill([
                'company_id' => (int) $invoice->company_id, 'location_id' => (int) $invoice->location_id, 'ledger_id' => (int) $invoice->customer_ledger_id,
                'side' => Bill::RECEIVABLE, 'bill_number' => $this->freeNumber((int) $invoice->customer_ledger_id, Bill::RECEIVABLE, (string) $invoice->invoice_number, 'invoice'),
                'bill_date' => (string) $invoice->invoice_date, 'due_date' => (string) ($invoice->due_date ?? $invoice->invoice_date), 'amount' => (string) $invoice->grand_total,
                'sales_invoice_id' => (int) $invoice->id, 'salesperson_id' => $invoice->assigned_to, 'is_opening' => false, 'created_by' => null,
            ])->save();

            return $bill;
        }, 3);
    }

    /** Set an approved sales return (credit note) against its invoice's bill, up to what is due on it; the rest stays on account. Once. */
    public function applyReturn(int $returnId): ?string
    {
        $return = DB::table('sales_returns')->where('id', $returnId)->whereNull('deleted_at')
            ->first(['id', 'company_id', 'customer_ledger_id', 'sales_invoice_id', 'return_date', 'return_number', 'grand_total', 'approval_status', 'approved_by']);

        if ($return === null || $return->approval_status !== 'approved') {
            return null;
        }

        $start = $this->years->booksStart((int) $return->company_id);

        if ($start === null || (string) $return->return_date < $start) {
            return null;
        }

        return DB::transaction(function () use ($return) {
            $this->lockParties([(int) $return->customer_ledger_id]);

            if (DB::table('bill_allocations')->where('sales_return_id', $return->id)->lockForUpdate()->exists()) {
                return null;   // applied already (or applied and undone by a person: their choice stands)
            }

            $billId = DB::table('bills')->where('sales_invoice_id', $return->sales_invoice_id)->whereNull('cancelled_at')->lockForUpdate()->value('id');

            if ($billId === null) {
                return null;   // the invoice has no bill (dated before the books, or cancelled): the credit stays on account
            }

            $available = $this->available([(int) $billId], null)[(int) $billId];
            $take = $this->min($available, (string) $return->grand_total);

            if (bccomp($take, '0', 2) <= 0) {
                return null;
            }

            $this->write((int) $return->company_id, (int) $billId, null, (int) $return->id, $take, (string) $return->return_date, 'credit_note', "return:{$return->id}:bill:{$billId}", null, $return->approved_by);

            return $take;
        }, 3);
    }

    /**
     * The sweep: bills for issued invoices that have none, cancelled invoices whose bill is still live, approved returns not set against their invoice's bill yet.
     *
     * @return array{bills: int, cancelled: int, credit_notes: int}
     */
    public function sync(?int $companyId = null): array
    {
        $done = ['bills' => 0, 'cancelled' => 0, 'credit_notes' => 0];
        $companies = DB::table('financial_years')->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))->distinct()->pluck('company_id');

        foreach ($companies as $company) {
            $start = $this->years->booksStart((int) $company);

            $missing = DB::table('sales_invoices as i')->where('i.company_id', $company)->whereNull('i.deleted_at')->where('i.status', 'issued')->where('i.invoice_date', '>=', $start)
                ->whereNotExists(fn ($q) => $q->from('bills')->whereColumn('bills.sales_invoice_id', 'i.id'))->orderBy('i.id')->limit(2000)->pluck('i.id');

            foreach ($missing as $id) {
                $this->syncInvoice((int) $id) !== null && $done['bills']++;
            }

            $gone = DB::table('sales_invoices as i')->join('bills', 'bills.sales_invoice_id', '=', 'i.id')->where('i.company_id', $company)
                ->where('i.status', 'cancelled')->whereNull('bills.cancelled_at')->orderBy('i.id')->limit(2000)->pluck('i.id');

            foreach ($gone as $id) {
                $this->syncInvoice((int) $id);
                $done['cancelled']++;
            }

            $returns = DB::table('sales_returns as r')->where('r.company_id', $company)->whereNull('r.deleted_at')->where('r.approval_status', 'approved')->where('r.return_date', '>=', $start)
                ->whereNotExists(fn ($q) => $q->from('bill_allocations')->whereColumn('bill_allocations.sales_return_id', 'r.id'))
                ->whereExists(fn ($q) => $q->from('bills')->whereColumn('bills.sales_invoice_id', 'r.sales_invoice_id')->whereNull('bills.cancelled_at')
                    ->whereRaw('bills.amount > (SELECT COALESCE(SUM(a.amount), 0) FROM bill_allocations a WHERE a.bill_id = bills.id)'))
                ->orderBy('r.id')->limit(2000)->pluck('r.id');

            foreach ($returns as $id) {
                $this->applyReturn((int) $id) !== null && $done['credit_notes']++;
            }
        }

        return $done;
    }

    // ---- posting ------------------------------------------------------------------------------------------------

    /**
     * What posting a voucher does to the bills — called by VoucherPoster **inside its transaction**, the voucher already locked: new bills from the lines that
     * charge a party, settlements from the lines that pay one. Posting a reversal undoes everything the original voucher did to bills.
     *
     * @param  Collection<int, VoucherLine>  $lines
     */
    public function applyPosting(Voucher $voucher, Collection $lines): void
    {
        if ($voucher->reverses_voucher_id !== null) {
            $this->undoVoucher((int) $voucher->reverses_voucher_id, $voucher);

            return;
        }

        $types = DB::table('ledgers')->whereIn('id', $lines->pluck('ledger_id')->unique()->all())->pluck('ledger_type', 'id');
        $party = $lines->filter(fn (VoucherLine $l) => self::roleOf((string) ($types[$l->ledger_id] ?? ''), bccomp((string) $l->debit, '0', 2) > 0) !== null)->values();

        if ($party->isEmpty()) {
            return;
        }

        $this->lockParties($party->pluck('ledger_id')->map(fn ($id) => (int) $id)->all());
        $companyId = (int) $voucher->company_id;
        $on = $voucher->voucher_date->toDateString();

        foreach ($party as $line) {
            $isDebit = bccomp((string) $line->debit, '0', 2) > 0;
            $ledgerType = (string) $types[$line->ledger_id];
            $role = (string) self::roleOf($ledgerType, $isDebit);
            $side = (string) self::sideForType($ledgerType);
            $amount = $isDebit ? (string) $line->debit : (string) $line->credit;
            $mode = self::modeFor($voucher->voucher_type, $role, $line->bill_mode);

            if ($role === 'charge') {
                $mode === 'new' && $this->billFromLine($voucher, $line, $side, $amount);

                continue;
            }

            if ($mode === 'named') {
                $planned = DB::table('voucher_line_bills')->where('voucher_line_id', $line->getKey())->orderBy('id')->get(['bill_id', 'amount']);
                $available = $this->available($planned->pluck('bill_id')->map(fn ($id) => (int) $id)->all(), (int) $voucher->getKey());
                $left = $amount;

                foreach ($planned as $p) {
                    $bill = DB::table('bills')->where('id', $p->bill_id)->first(['ledger_id', 'side', 'bill_date', 'cancelled_at']);

                    if ($bill === null || (int) $bill->ledger_id !== (int) $line->ledger_id || $bill->side !== $side || (string) $bill->bill_date > $on) {
                        continue;
                    }

                    $take = $this->min($this->min((string) $p->amount, $available[(int) $p->bill_id] ?? '0.00'), $left);

                    if (bccomp($take, '0', 2) > 0) {
                        $this->write($companyId, (int) $p->bill_id, (int) $line->getKey(), null, $take, $on, 'named', "line:{$line->getKey()}:bill:{$p->bill_id}", null, $voucher->approved_by);
                        $left = bcsub($left, $take, 2);
                    }
                }
            } elseif ($mode === 'oldest') {
                $this->oldestFirst($companyId, (int) $line->ledger_id, $side, 'line', (int) $line->getKey(), $amount, $on, 'oldest', $voucher->approved_by, (int) $voucher->getKey(), null, "line:{$line->getKey()}");
            }
        }
    }

    // ---- what a person does ----------------------------------------------------------------------------------------

    /**
     * Set money on account (a posted voucher line, or an approved return) against bills of the same party: `$amounts` = bill id => amount. Both the money and
     * each bill must be at a branch the person works in; never more than is left of the money or is due on a bill (less what waiting vouchers reserved).
     *
     * @param  array<int|string, mixed>  $amounts
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function settle(int $ledgerId, string $source, int $sourceId, array $amounts, User $actor): string
    {
        $clean = [];

        foreach ($amounts as $billId => $amount) {
            $amount = str_replace([',', ' ', '₹'], '', trim((string) $amount));

            if ($amount === '') {
                continue;
            }

            if (! ctype_digit((string) $billId) || ($money = $this->money($amount)) === null) {
                throw ValidationException::withMessages(['amounts' => 'Enter each amount as a figure, to the paisa (for example 12500.50).']);
            }

            if (bccomp($money, '0', 2) > 0) {
                $clean[(int) $billId] = $money;
            }
        }

        if ($clean === []) {
            throw ValidationException::withMessages(['amounts' => 'Enter how much goes against at least one bill.']);
        }

        return DB::transaction(function () use ($ledgerId, $source, $sourceId, $clean, $actor) {
            [$companyId, $side, $reach] = $this->party($ledgerId, $actor);
            $this->lockParties([$ledgerId]);
            [$amount, $sourceLocation] = $this->source($companyId, $ledgerId, $side, $source, $sourceId);

            if ($reach !== null && ! in_array($sourceLocation, $reach, true)) {
                throw new FieldRuleException('That money was received or paid at a branch you do not work in.');
            }

            $left = $this->figures->unallocatedNow($source, $sourceId, $amount);
            $total = array_reduce($clean, fn (string $c, string $a) => bcadd($c, $a, 2), '0.00');

            if (bccomp($total, $left, 2) > 0) {
                throw new FieldRuleException('Only ₹'.Format::number($left, 2).' of that money is still on account; the amounts add up to ₹'.Format::number($total, 2).'.');
            }

            $bills = Bill::withoutGlobalScopes(Tenancy::SCOPES)->whereIn('id', array_keys($clean))->lockForUpdate()->get()->keyBy('id');
            $available = $this->available(array_keys($clean), null);
            $today = now()->toDateString();
            $batch = (string) Str::uuid();

            foreach ($clean as $billId => $take) {
                $bill = $bills->get($billId);

                if ($bill === null || (int) $bill->company_id !== $companyId || (int) $bill->ledger_id !== $ledgerId || $bill->side !== $side || $bill->isCancelled()
                    || ($reach !== null && ! in_array((int) $bill->location_id, $reach, true))) {
                    throw new FieldRuleException('One of those bills is not an open bill of this party at your branches.');
                }

                if (bccomp($take, $available[$billId], 2) > 0) {
                    throw new FieldRuleException('Only ₹'.Format::number($available[$billId], 2)." can go against {$bill->bill_number} (what is due, less what vouchers waiting for approval have named).");
                }

                $this->write($companyId, $billId, $source === 'line' ? $sourceId : null, $source === 'return' ? $sourceId : null, $take, $today, 'settled', "settle:{$batch}:{$billId}", null, (int) $actor->getKey());
                activity('bills')->causedBy($actor)->performedOn($bill)->event('settled')->withProperties(['source' => $source, 'source_id' => $sourceId, 'amount' => $take])->log('settled');
            }

            return $total;
        }, 3);
    }

    /**
     * Set every bit of the party's money on account against its bills, oldest money against oldest bills — at the branches the person works in.
     *
     * @throws FieldRuleException
     */
    public function settleOldestFirst(int $ledgerId, User $actor): string
    {
        return DB::transaction(function () use ($ledgerId, $actor) {
            [$companyId, $side, $reach] = $this->party($ledgerId, $actor);
            $this->lockParties([$ledgerId]);
            $today = now()->toDateString();
            $total = '0.00';
            $batch = (string) Str::uuid();

            foreach ($this->figures->money($companyId, $side, $today, $reach, [$ledgerId]) as $money) {
                $left = $this->figures->unallocatedNow($money->source, (int) $money->source_id, (string) $money->amount);

                if (bccomp($left, '0', 2) > 0) {
                    $total = bcadd($total, $this->oldestFirst($companyId, $ledgerId, $side, $money->source, (int) $money->source_id, $left, $today, 'settled', (int) $actor->getKey(), null, $reach, "settle:{$batch}:{$money->source}{$money->source_id}"), 2);
                }
            }

            if (bccomp($total, '0', 2) > 0) {
                activity('bills')->causedBy($actor)->event('settled_oldest_first')->withProperties(['ledger_id' => $ledgerId, 'amount' => $total])->log('settled oldest first');
            }

            return $total;
        }, 3);
    }

    /**
     * Take a settlement back (with a reason): the money is on account again and the bill is due again. The books do not change.
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function undo(int $allocationId, string $reason, User $actor): void
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Say why it is undone (5 to 500 characters).']);
        }

        DB::transaction(function () use ($allocationId, $reason, $actor) {
            $first = BillAllocation::withoutGlobalScopes(Tenancy::SCOPES)->find($allocationId);
            $bill = $first === null ? null : Bill::withoutGlobalScopes(Tenancy::SCOPES)->find($first->bill_id);

            if ($first === null || $bill === null || (int) $bill->company_id !== (int) $this->tenant->activeCompanyId()) {
                throw new FieldRuleException('That settlement no longer exists.');
            }

            [, , $reach] = $this->party((int) $bill->ledger_id, $actor);
            $this->lockParties([(int) $bill->ledger_id]);
            $row = BillAllocation::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($allocationId)->lockForUpdate()->firstOrFail();

            if ($reach !== null && ! in_array((int) $bill->location_id, $reach, true)) {
                throw new FieldRuleException('That bill belongs to a branch you do not work in.');
            }

            if (bccomp((string) $row->amount, '0', 2) <= 0 || BillAllocation::withoutGlobalScopes(Tenancy::SCOPES)->where('undoes_id', $row->id)->lockForUpdate()->exists()) {
                throw new FieldRuleException('That settlement has been undone already.');
            }

            $this->undoRow($row, $reason, (int) $actor->getKey());
            activity('bills')->causedBy($actor)->performedOn($bill)->event('settlement_undone')->withProperties(['allocation' => $row->id, 'amount' => (string) $row->amount, 'reason' => $reason])->log('settlement undone');
        }, 3);
    }

    // ---- internals --------------------------------------------------------------------------------------------------

    /** @param  list<int>  $ledgerIds */
    private function lockParties(array $ledgerIds): void
    {
        $ids = array_values(array_unique($ledgerIds));
        sort($ids);
        DB::table('ledgers')->whereIn('id', $ids === [] ? [0] : $ids)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * What may still be set against each bill now: due − reserved by waiting vouchers (other than `$exceptVoucherId`). Locking reads.
     *
     * @param  list<int>  $billIds
     * @return array<int, string>
     */
    private function available(array $billIds, ?int $exceptVoucherId): array
    {
        $due = $this->figures->dueNow($billIds);
        $reserved = $this->figures->reserved($billIds, $exceptVoucherId, true);
        $out = [];

        foreach ($billIds as $id) {
            $left = bcsub($due[$id] ?? '0.00', $reserved[$id] ?? '0.00', 2);
            $out[$id] = bccomp($left, '0', 2) > 0 ? $left : '0.00';
        }

        return $out;
    }

    /**
     * Set money against the party's oldest open bills (due date, then bill date) dated on or before `$on`, up to `$amount`; returns how much was set.
     *
     * @param  list<int>|null  $reach
     */
    private function oldestFirst(int $companyId, int $ledgerId, string $side, string $source, int $sourceId, string $amount, string $on, string $kind, ?int $by, ?int $exceptVoucherId, ?array $reach, string $keyPrefix): string
    {
        $billIds = DB::table('bills')->where('company_id', $companyId)->where('ledger_id', $ledgerId)->where('side', $side)->whereNull('cancelled_at')->where('bill_date', '<=', $on)
            ->when($reach !== null, fn ($q) => $q->whereIn('location_id', $reach === [] ? [0] : $reach))
            ->orderBy('due_date')->orderBy('bill_date')->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $available = $this->available($billIds, $exceptVoucherId);
        $left = $amount;
        $total = '0.00';

        foreach ($billIds as $billId) {
            if (bccomp($left, '0', 2) <= 0) {
                break;
            }

            $take = $this->min($available[$billId], $left);

            if (bccomp($take, '0', 2) > 0) {
                $this->write($companyId, $billId, $source === 'line' ? $sourceId : null, $source === 'return' ? $sourceId : null, $take, $on, $kind, "{$keyPrefix}:bill:{$billId}", null, $by);
                $left = bcsub($left, $take, 2);
                $total = bcadd($total, $take, 2);
            }
        }

        return $total;
    }

    /** A posted line that charges a party and asked for a new bill. */
    private function billFromLine(Voucher $voucher, VoucherLine $line, string $side, string $amount): void
    {
        $billDate = $line->bill_date !== null ? Carbon::parse($line->bill_date)->toDateString() : $voucher->voucher_date->toDateString();
        $creditDays = (int) (DB::table('ledgers')->where('id', $line->ledger_id)->value('credit_days') ?? 0);
        $due = $line->bill_due_date !== null ? Carbon::parse($line->bill_due_date)->toDateString() : Carbon::parse($billDate)->addDays($creditDays)->toDateString();
        $number = trim((string) ($line->bill_reference ?: $voucher->reference_no ?: $voucher->voucher_number));

        $bill = new Bill;
        $bill->forceFill([
            'company_id' => (int) $voucher->company_id, 'location_id' => (int) $voucher->location_id, 'ledger_id' => (int) $line->ledger_id, 'side' => $side,
            'bill_number' => $this->freeNumber((int) $line->ledger_id, $side, $number, $voucher->voucher_number),
            'bill_date' => $billDate, 'due_date' => $due, 'amount' => $amount, 'voucher_line_id' => (int) $line->getKey(),
            'is_opening' => $voucher->voucher_type === VoucherType::Opening, 'created_by' => $voucher->approved_by,
        ])->save();
    }

    /** A bill number not taken by another live bill of the party (the voucher's checks make a clash rare; the number gets a suffix rather than failing the posting). */
    private function freeNumber(int $ledgerId, string $side, string $number, string $suffix): string
    {
        $number = mb_substr($number, 0, 60);
        $taken = fn (string $n) => DB::table('bills')->where('ledger_id', $ledgerId)->where('side', $side)->where('bill_number', $n)->whereNull('cancelled_at')->lockForUpdate()->exists();

        if (! $taken($number)) {
            return $number;
        }

        $other = mb_substr($number, 0, 60 - mb_strlen($suffix) - 3)." ({$suffix})";

        return $taken($other) ? mb_substr($number, 0, 45).' #'.Str::lower(Str::random(6)) : $other;
    }

    /** Posting a reversal: the original voucher's settlements are undone and the bills it entered are cancelled (with what was set against them). */
    private function undoVoucher(int $originalId, Voucher $reversal): void
    {
        $lineIds = DB::table('voucher_lines')->where('voucher_id', $originalId)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $bills = Bill::withoutGlobalScopes(Tenancy::SCOPES)->whereIn('voucher_line_id', $lineIds === [] ? [0] : $lineIds)->whereNull('cancelled_at')->get();
        $parties = DB::table('voucher_lines')->whereIn('id', $lineIds === [] ? [0] : $lineIds)->pluck('ledger_id')->map(fn ($id) => (int) $id)->merge($bills->pluck('ledger_id'))->all();
        $this->lockParties($parties);
        $reason = mb_substr("Voucher reversed by {$reversal->voucher_number}", 0, 500);

        foreach ($this->liveRows(fn ($q) => $q->whereIn('a.voucher_line_id', $lineIds === [] ? [0] : $lineIds)) as $row) {
            $this->undoRow($row, $reason, $reversal->approved_by);
        }

        foreach ($bills as $bill) {
            $this->cancelLocked($bill, $reason, $reversal->approved_by);
        }
    }

    /** Cancel a bill (the party already locked): whatever was set against it goes back on account. */
    private function cancelLocked(Bill $bill, string $reason, ?int $by): void
    {
        foreach ($this->liveRows(fn ($q) => $q->where('a.bill_id', $bill->id)) as $row) {
            $this->undoRow($row, $reason, $by);
        }

        $bill->forceFill(['cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 500)])->save();
    }

    /**
     * Positive allocations not undone yet, locked.
     *
     * @param  callable(Builder): mixed  $where
     * @return Collection<int, BillAllocation>
     */
    private function liveRows(callable $where): Collection
    {
        $ids = DB::table('bill_allocations as a')->where('a.amount', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('bill_allocations as u')->whereColumn('u.undoes_id', 'a.id'))
            ->tap($where)->lockForUpdate()->pluck('a.id');

        return BillAllocation::withoutGlobalScopes(Tenancy::SCOPES)->whereIn('id', $ids->all() === [] ? [0] : $ids->all())->orderBy('id')->get();
    }

    private function undoRow(BillAllocation $row, string $reason, ?int $by): void
    {
        $this->write((int) $row->company_id, (int) $row->bill_id, $row->voucher_line_id, $row->sales_return_id, bcmul((string) $row->amount, '-1', 2), now()->toDateString(),
            'undone', "undo:{$row->id}", $reason, $by, (int) $row->id);
    }

    private function write(int $companyId, int $billId, ?int $lineId, ?int $returnId, string $amount, string $on, string $kind, string $key, ?string $reason, ?int $by, ?int $undoes = null): void
    {
        DB::table('bill_allocations')->insert([
            'company_id' => $companyId, 'bill_id' => $billId, 'voucher_line_id' => $lineId, 'sales_return_id' => $returnId, 'amount' => $amount,
            'allocated_on' => $on, 'kind' => $kind, 'undoes_id' => $undoes, 'entry_key' => mb_substr($key, 0, 80), 'reason' => $reason, 'created_by' => $by, 'created_at' => now(),
        ]);
    }

    /**
     * The party a person is working on: company, side and the branches they reach.
     *
     * @return array{0: int, 1: string, 2: list<int>|null}
     *
     * @throws FieldRuleException
     */
    private function party(int $ledgerId, User $actor): array
    {
        $companyId = (int) $this->tenant->activeCompanyId();
        $type = DB::table('ledgers')->where('company_id', $companyId)->where('id', $ledgerId)->whereNull('deleted_at')->value('ledger_type');
        $side = $type === null ? null : self::sideForType((string) $type);

        if ($side === null) {
            throw new FieldRuleException('Bills are kept for customers and suppliers of this company only.');
        }

        // a person sets money against bills (or undoes it) only with the right to, and only on a side they may see
        if (! $actor->can('outstanding.edit') || ! Gate::forUser($actor)->allows('outstanding.side', $side)) {
            throw new AuthorizationException('You may not set money against these bills.');
        }

        return [$companyId, $side, $this->tenant->accessibleLocationIdsFor($actor, $companyId)];
    }

    /**
     * A source of money of this party on the paying side: its amount and branch.
     *
     * @return array{0: string, 1: int}
     *
     * @throws FieldRuleException
     */
    private function source(int $companyId, int $ledgerId, string $side, string $source, int $id): array
    {
        if ($source === 'return') {
            $row = $side === Bill::RECEIVABLE ? DB::table('sales_returns')->where('id', $id)->where('company_id', $companyId)->where('customer_ledger_id', $ledgerId)
                ->where('approval_status', 'approved')->whereNull('deleted_at')->first(['grand_total', 'location_id', 'return_date']) : null;

            if ($row === null || (string) $row->return_date < (string) $this->years->booksStart($companyId)) {
                throw new FieldRuleException('That credit note is not money of this customer that can be set against bills.');
            }

            return [(string) $row->grand_total, (int) $row->location_id];
        }

        $row = $source === 'line' ? DB::table('voucher_lines as vl')->join('vouchers as v', 'v.id', '=', 'vl.voucher_id')
            ->where('vl.id', $id)->where('vl.company_id', $companyId)->where('vl.ledger_id', $ledgerId)
            ->whereNotNull('v.posted_at')->whereNull('v.reversed_at')->whereNull('v.reverses_voucher_id')
            ->where(fn ($q) => $q->whereNull('vl.bill_mode')->orWhere('vl.bill_mode', '<>', 'source'))   // an automatic credit note's line: its return is the money
            ->first(['vl.debit', 'vl.credit', 'v.location_id']) : null;
        $amount = $row === null ? '0' : (string) ($side === Bill::RECEIVABLE ? $row->credit : $row->debit);

        if ($row === null || bccomp($amount, '0', 2) <= 0) {
            throw new FieldRuleException('That is not money of this party in the books that can be set against bills.');
        }

        return [$amount, (int) $row->location_id];
    }

    private function money(string $typed): ?string
    {
        return preg_match('/^\d{1,13}(\.\d{1,2})?$/', $typed) === 1 ? bcadd($typed, '0', 2) : null;
    }

    private function min(string $a, string $b): string
    {
        return bccomp($a, $b, 2) <= 0 ? $a : $b;
    }

    /**
     * For the views: the bills and allocations that a posted voucher made.
     *
     * @return array{bills: \Illuminate\Database\Eloquent\Collection<int, Bill>, allocations: Collection<int, stdClass>}
     */
    public function madeBy(Voucher $voucher): array
    {
        $lineIds = DB::table('voucher_lines')->where('voucher_id', $voucher->getKey())->pluck('id')->all();

        return [
            'bills' => Bill::withoutGlobalScopes(Tenancy::SCOPES)->whereIn('voucher_line_id', $lineIds === [] ? [0] : $lineIds)->orderBy('id')->get(),
            'allocations' => DB::table('bill_allocations as a')->join('bills as b', 'b.id', '=', 'a.bill_id')->whereIn('a.voucher_line_id', $lineIds === [] ? [0] : $lineIds)
                ->orderBy('a.id')->get(['a.id', 'a.voucher_line_id', 'a.amount', 'a.kind', 'a.allocated_on', 'b.id as bill_id', 'b.bill_number', 'b.ledger_id']),
        ];
    }
}
