<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Bill;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Every figure of the receivables and payables (A2) — **the only place they are worked out**: what is still due on each bill, the ageing, the money not yet set
 * against any bill (*on account*), a party's position, what waiting vouchers reserve. The outstanding pages, the reports, the credit check and BillBook's own
 * checks all ask here; nothing re-sums bills or allocations anywhere else.
 *
 *  - What is due on a bill = its amount − the money set against it (`bill_allocations`, undone rows negative), counting only what is dated on or before the day asked.
 *  - **Money on account** = the part of a posted voucher line on the paying side (a customer credited, a supplier debited) — or of an approved sales return — that is
 *    not set against any bill yet. A voucher that was reversed, and the reversal itself, are not money (their settlements were undone when the reversal was posted).
 *  - A party's **net** = what is due on its bills − its money on account. Nothing counts from before the books begin (those balances are opening bills).
 *
 * Figures are for one company and, when `$locationIds` is given, those branches only (bills and money by the branch they belong to); null = every branch
 * (the credit check and the system). Read-only.
 */
final class Outstanding
{
    /** Ageing by days past the due date. */
    public const BUCKETS = ['not_due' => 'Not due', 'd30' => '1–30 days', 'd60' => '31–60 days', 'd90' => '61–90 days', 'over90' => 'Over 90 days'];

    public function __construct(private readonly FinancialYears $years) {}

    /**
     * Live bills with what is still due on them as on a day: id, location_id, ledger_id, party, party_code, bill_number, bill_date, due_date, amount, settled,
     * outstanding, days_overdue, sales_invoice_id, voucher_line_id, salesperson_id, is_opening. Ordered oldest due first.
     *
     * Filters: ledger_id, salesperson_id, location_id, search (party or bill number), overdue (only bills past due).
     *
     * @param  list<int>|null  $locationIds
     * @param  array<string, mixed>  $filters
     */
    public function bills(int $companyId, string $side, string $asOf, ?array $locationIds = null, array $filters = [], bool $openOnly = true): Builder
    {
        $settled = DB::table('bill_allocations')->where('company_id', $companyId)->where('allocated_on', '<=', $asOf)
            ->groupBy('bill_id')->select('bill_id')->selectRaw('SUM(amount) AS settled');
        $search = trim((string) ($filters['search'] ?? ''));

        $query = DB::table('bills')
            ->leftJoinSub($settled, 's', 's.bill_id', '=', 'bills.id')
            ->join('ledgers', 'ledgers.id', '=', 'bills.ledger_id')
            ->where('bills.company_id', $companyId)->where('bills.side', $side)->whereNull('bills.cancelled_at')->where('bills.bill_date', '<=', $asOf)
            ->when($locationIds !== null, fn (Builder $q) => $q->whereIn('bills.location_id', $locationIds === [] ? [0] : $locationIds))
            ->when(isset($filters['ledger_id']), fn (Builder $q) => $q->where('bills.ledger_id', (int) $filters['ledger_id']))
            ->when(isset($filters['salesperson_id']), fn (Builder $q) => $q->where('bills.salesperson_id', (int) $filters['salesperson_id']))
            ->when(isset($filters['location_id']), fn (Builder $q) => $q->where('bills.location_id', (int) $filters['location_id']))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('ledgers.name', 'like', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('bills.bill_number', 'like', '%'.addcslashes($search, '%_\\').'%')))
            ->when(! empty($filters['overdue']), fn (Builder $q) => $q->where('bills.due_date', '<', $asOf))
            ->select('bills.id', 'bills.location_id', 'bills.ledger_id', 'ledgers.name as party', 'ledgers.code as party_code', 'bills.bill_number', 'bills.bill_date', 'bills.due_date',
                'bills.amount', 'bills.sales_invoice_id', 'bills.voucher_line_id', 'bills.salesperson_id', 'bills.is_opening')
            ->selectRaw('COALESCE(s.settled, 0) AS settled')
            ->selectRaw('bills.amount - COALESCE(s.settled, 0) AS outstanding')
            ->selectRaw('DATEDIFF(?, bills.due_date) AS days_overdue', [$asOf])
            ->orderBy('bills.due_date')->orderBy('bills.bill_date')->orderBy('bills.id');

        return $openOnly ? $query->whereRaw('bills.amount - COALESCE(s.settled, 0) > 0') : $query;
    }

    /**
     * Money not yet set against any bill, as on a day: one row per posted voucher line (and, for receivables, approved sales return) with something left —
     * source (line | return), source_id, voucher_id (lines only), ledger_id, location_id, on_date, number, what, amount, used, unallocated. Oldest first.
     *
     * @param  list<int>|null  $locationIds
     * @param  list<int>|null  $ledgerIds
     * @return Collection<int, stdClass>
     */
    public function money(int $companyId, string $side, string $asOf, ?array $locationIds = null, ?array $ledgerIds = null): Collection
    {
        $start = $this->years->booksStart($companyId);

        if ($start === null) {
            return collect();
        }

        $receivable = $side === Bill::RECEIVABLE;
        $column = $receivable ? 'vl.credit' : 'vl.debit';
        $usedByLine = DB::table('bill_allocations')->where('company_id', $companyId)->whereNotNull('voucher_line_id')->where('allocated_on', '<=', $asOf)
            ->groupBy('voucher_line_id')->select('voucher_line_id')->selectRaw('SUM(amount) AS used');

        $lines = DB::table('voucher_lines as vl')
            ->join('vouchers as v', 'v.id', '=', 'vl.voucher_id')
            ->join('ledgers as l', 'l.id', '=', 'vl.ledger_id')
            ->leftJoinSub($usedByLine, 'u', 'u.voucher_line_id', '=', 'vl.id')
            ->where('vl.company_id', $companyId)->whereNull('vl.deleted_at')
            ->whereNotNull('v.posted_at')->whereNull('v.reversed_at')->whereNull('v.reverses_voucher_id')->where('v.voucher_date', '<=', $asOf)
            ->where('l.ledger_type', $receivable ? 'customer' : 'supplier')->where($column, '>', 0)
            // an automatic credit note's line: its return is the money (below), set against bills by itself — counting the line too would count it twice
            ->where(fn (Builder $q) => $q->whereNull('vl.bill_mode')->orWhere('vl.bill_mode', '<>', 'source'))
            ->when($locationIds !== null, fn (Builder $q) => $q->whereIn('v.location_id', $locationIds === [] ? [0] : $locationIds))
            ->when($ledgerIds !== null, fn (Builder $q) => $q->whereIn('vl.ledger_id', $ledgerIds === [] ? [0] : $ledgerIds))
            ->whereRaw("{$column} - COALESCE(u.used, 0) > 0")
            ->selectRaw("'line' AS source, vl.id AS source_id, v.id AS voucher_id, vl.ledger_id, v.location_id, v.voucher_date AS on_date, v.voucher_number AS number, v.voucher_type AS what")
            ->selectRaw("{$column} AS amount, COALESCE(u.used, 0) AS used, {$column} - COALESCE(u.used, 0) AS unallocated")
            ->get();

        $returns = collect();

        if ($receivable) {
            $usedByReturn = DB::table('bill_allocations')->where('company_id', $companyId)->whereNotNull('sales_return_id')->where('allocated_on', '<=', $asOf)
                ->groupBy('sales_return_id')->select('sales_return_id')->selectRaw('SUM(amount) AS used');

            $returns = DB::table('sales_returns as r')
                ->leftJoinSub($usedByReturn, 'u', 'u.sales_return_id', '=', 'r.id')
                ->where('r.company_id', $companyId)->whereNull('r.deleted_at')->where('r.approval_status', 'approved')
                ->where('r.return_date', '>=', $start)->where('r.return_date', '<=', $asOf)
                ->when($locationIds !== null, fn (Builder $q) => $q->whereIn('r.location_id', $locationIds === [] ? [0] : $locationIds))
                ->when($ledgerIds !== null, fn (Builder $q) => $q->whereIn('r.customer_ledger_id', $ledgerIds === [] ? [0] : $ledgerIds))
                ->whereRaw('r.grand_total - COALESCE(u.used, 0) > 0')
                ->selectRaw("'return' AS source, r.id AS source_id, NULL AS voucher_id, r.customer_ledger_id AS ledger_id, r.location_id, r.return_date AS on_date, r.return_number AS number, 'credit_note' AS what")
                ->selectRaw('r.grand_total AS amount, COALESCE(u.used, 0) AS used, r.grand_total - COALESCE(u.used, 0) AS unallocated')
                ->get();
        }

        return $lines->concat($returns)->sortBy(fn (stdClass $r) => $r->on_date.'|'.$r->source.'|'.str_pad((string) $r->source_id, 12, '0', STR_PAD_LEFT))->values();
    }

    /**
     * One row per party with something due or on account: ledger_id, party, party_code, city, state, bills, outstanding, the ageing buckets, overdue,
     * oldest_due, on_account, net. Largest net first.
     *
     * @param  list<int>|null  $locationIds
     * @param  array<string, mixed>  $filters  as bills(), plus overdue (only parties with something past due)
     * @return Collection<int, stdClass>
     */
    public function parties(int $companyId, string $side, string $asOf, ?array $locationIds = null, array $filters = []): Collection
    {
        $bills = $this->bills($companyId, $side, $asOf, $locationIds, array_diff_key($filters, ['overdue' => 1]));
        $grouped = DB::query()->fromSub($bills->reorder(), 'b')->groupBy('b.ledger_id')
            ->select('b.ledger_id')
            ->selectRaw('MAX(b.party) AS party, MAX(b.party_code) AS party_code, COUNT(*) AS bills, SUM(b.outstanding) AS outstanding, MIN(b.due_date) AS oldest_due')
            ->selectRaw('SUM(CASE WHEN b.days_overdue <= 0 THEN b.outstanding ELSE 0 END) AS not_due')
            ->selectRaw('SUM(CASE WHEN b.days_overdue BETWEEN 1 AND 30 THEN b.outstanding ELSE 0 END) AS d30')
            ->selectRaw('SUM(CASE WHEN b.days_overdue BETWEEN 31 AND 60 THEN b.outstanding ELSE 0 END) AS d60')
            ->selectRaw('SUM(CASE WHEN b.days_overdue BETWEEN 61 AND 90 THEN b.outstanding ELSE 0 END) AS d90')
            ->selectRaw('SUM(CASE WHEN b.days_overdue > 90 THEN b.outstanding ELSE 0 END) AS over90')
            ->get()->keyBy('ledger_id');

        // money on account counts for the parties shown (with a salesperson or a search, only those parties); without such a filter every party with money shows
        $narrowed = isset($filters['salesperson_id']) || trim((string) ($filters['search'] ?? '')) !== '' || isset($filters['ledger_id']);
        $money = $this->money($companyId, $side, $asOf, $locationIds, $narrowed ? $grouped->keys()->map(fn ($k) => (int) $k)->all() : null)
            ->when(isset($filters['location_id']), fn (Collection $c) => $c->where('location_id', (int) $filters['location_id']))
            ->groupBy('ledger_id')->map(fn (Collection $rows) => $rows->reduce(fn (string $c, stdClass $r) => bcadd($c, (string) $r->unallocated, 2), '0.00'));

        $ids = $grouped->keys()->merge($money->keys())->unique()->map(fn ($k) => (int) $k)->values()->all();
        $names = DB::table('ledgers')->whereIn('id', $ids === [] ? [0] : $ids)->get(['id', 'name', 'code'])->keyBy('id');
        $places = $this->places($ids);

        $rows = collect($ids)->map(function (int $id) use ($grouped, $money, $names, $places): stdClass {
            $b = $grouped->get($id);
            $outstanding = bcadd((string) ($b->outstanding ?? '0'), '0', 2);
            $onAccount = bcadd((string) ($money->get($id) ?? '0'), '0', 2);
            $row = new stdClass;

            foreach ([
                'ledger_id' => $id, 'party' => $names->get($id)->name ?? '', 'party_code' => $names->get($id)->code ?? '',
                'city' => $places[$id]['city'] ?? null, 'state' => $places[$id]['state'] ?? null,
                'bills' => (int) ($b->bills ?? 0), 'outstanding' => $outstanding, 'oldest_due' => $b->oldest_due ?? null,
                'on_account' => $onAccount, 'net' => bcsub($outstanding, $onAccount, 2),
            ] as $key => $value) {
                $row->{$key} = $value;
            }

            foreach (array_keys(self::BUCKETS) as $bucket) {
                $row->{$bucket} = bcadd((string) ($b->{$bucket} ?? '0'), '0', 2);
            }

            $row->overdue = bcsub($outstanding, $row->not_due, 2);

            return $row;
        });

        return $rows
            ->when(! empty($filters['overdue']), fn (Collection $c) => $c->filter(fn (stdClass $r) => bccomp($r->overdue, '0', 2) > 0))
            ->sortByDesc(fn (stdClass $r) => (float) $r->net)->values();
    }

    /**
     * One party's position: outstanding on its bills, how much of it is overdue, money on account, net, and the bills themselves.
     *
     * @param  list<int>|null  $locationIds
     * @return array{outstanding: string, overdue: string, on_account: string, net: string, bills: Collection<int, stdClass>, money: Collection<int, stdClass>}
     */
    public function position(int $companyId, int $ledgerId, string $side, ?string $asOf = null, ?array $locationIds = null): array
    {
        $asOf ??= now()->toDateString();
        $bills = $this->bills($companyId, $side, $asOf, $locationIds, ['ledger_id' => $ledgerId])->get();
        $money = $this->money($companyId, $side, $asOf, $locationIds, [$ledgerId]);
        $sum = fn (Collection $rows, string $key) => $rows->reduce(fn (string $c, stdClass $r) => bcadd($c, (string) $r->{$key}, 2), '0.00');
        $outstanding = $sum($bills, 'outstanding');
        $onAccount = $sum($money, 'unallocated');

        return [
            'outstanding' => $outstanding, 'overdue' => $sum($bills->filter(fn (stdClass $b) => (int) $b->days_overdue > 0), 'outstanding'),
            'on_account' => $onAccount, 'net' => bcsub($outstanding, $onAccount, 2), 'bills' => $bills, 'money' => $money,
        ];
    }

    /**
     * What vouchers waiting for approval (or approved and not yet posted) have named against these bills — reserved, so two vouchers cannot settle the same
     * amount twice. A **locking read** when asked inside a writer's transaction (it must see what another transaction has just committed).
     *
     * @param  list<int>  $billIds
     * @return array<int, string> bill id => reserved
     */
    public function reserved(array $billIds, ?int $exceptVoucherId = null, bool $locking = false): array
    {
        if ($billIds === []) {
            return [];
        }

        $rows = DB::table('voucher_line_bills as lb')
            ->join('voucher_lines as vl', 'vl.id', '=', 'lb.voucher_line_id')
            ->join('vouchers as v', 'v.id', '=', 'vl.voucher_id')
            ->whereIn('lb.bill_id', $billIds)->whereIn('v.approval_status', ['pending', 'approved'])->whereNull('v.posted_at')->whereNull('v.cancelled_at')
            ->when($exceptVoucherId !== null, fn (Builder $q) => $q->where('v.id', '<>', $exceptVoucherId))
            ->when($locking, fn (Builder $q) => $q->lockForUpdate())
            ->get(['lb.bill_id', 'lb.amount']);

        $out = [];

        foreach ($rows as $row) {
            $out[(int) $row->bill_id] = bcadd($out[(int) $row->bill_id] ?? '0.00', (string) $row->amount, 2);
        }

        return $out;
    }

    /**
     * What is still due on each of these bills now. For a writer (the default) the bills and their settlements are read with **locking reads**; a form's
     * preview reads them plainly. A cancelled bill is due nothing.
     *
     * @param  list<int>  $billIds
     * @return array<int, string> bill id => outstanding
     */
    public function dueNow(array $billIds, bool $locking = true): array
    {
        if ($billIds === []) {
            return [];
        }

        $bills = DB::table('bills')->whereIn('id', $billIds)->when($locking, fn (Builder $q) => $q->lockForUpdate())->get(['id', 'amount', 'cancelled_at'])->keyBy('id');
        $settled = [];

        foreach (DB::table('bill_allocations')->whereIn('bill_id', $billIds)->when($locking, fn (Builder $q) => $q->lockForUpdate())->get(['bill_id', 'amount']) as $row) {
            $settled[(int) $row->bill_id] = bcadd($settled[(int) $row->bill_id] ?? '0.00', (string) $row->amount, 2);
        }

        $out = [];

        foreach ($billIds as $id) {
            $bill = $bills->get($id);
            $out[$id] = $bill === null || $bill->cancelled_at !== null ? '0.00' : bcsub((string) $bill->amount, $settled[$id] ?? '0.00', 2);
        }

        return $out;
    }

    /** What is left of a source of money to set against bills now (a locking read): a posted voucher line's paying side, or an approved return. */
    public function unallocatedNow(string $source, int $id, string $amount): string
    {
        $used = DB::table('bill_allocations')->where($source === 'return' ? 'sales_return_id' : 'voucher_line_id', $id)->lockForUpdate()->get(['amount'])
            ->reduce(fn (string $c, stdClass $r) => bcadd($c, (string) $r->amount, 2), '0.00');

        return bcsub($amount, $used, 2);
    }

    /**
     * Each party's city and state, from its default billing address (else its first).
     *
     * @param  list<int>  $ledgerIds
     * @return array<int, array{city: string|null, state: string|null}>
     */
    public function places(array $ledgerIds): array
    {
        if ($ledgerIds === []) {
            return [];
        }

        $rows = DB::table('ledger_addresses as a')->leftJoin('states as s', 's.id', '=', 'a.state_id')
            ->whereIn('a.ledger_id', $ledgerIds)->whereNull('a.deleted_at')
            ->orderByDesc('a.is_default_billing')->orderBy('a.id')->get(['a.ledger_id', 'a.city', 's.name as state']);

        $out = [];

        foreach ($rows as $row) {
            $out[(int) $row->ledger_id] ??= ['city' => $row->city, 'state' => $row->state];
        }

        return $out;
    }
}
