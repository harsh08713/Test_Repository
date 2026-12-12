<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\LedgerEntry;
use App\Modules\Shared\Support\Format;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The figures of the books — the only place they are worked out (the trial balance, a ledger's statement, the day book; the reports and screens read them
 * from here, never a second formula). Read-only, and only from `ledger_entries` (posted vouchers), through the model's company and branch scopes: a person
 * restricted to some branches sees the books of those branches.
 *
 *  - **Opening** of a period = everything dated before its first day, plus the opening balances (which are dated the day the books begin).
 *  - **Closing** = opening + debits − credits of the period. A positive figure is a **debit balance** (Dr), a negative one a **credit balance** (Cr).
 *  - Income and expense accounts run on from year to year until a year is closed (A4); the trial balance still balances.
 *
 * Dates are bound, never `curdate()` (a test's clock and the screen must agree).
 */
final class BookFigures
{
    /**
     * One row per account that has anything in the period or before it: opening, the period's debits and credits, closing — each balance on its side.
     *
     * @return Collection<int, array{ledger_id: int, code: string, ledger: string, ledger_type: string, group_code: string, group_name: string, nature: string,
     *     opening_debit: string, opening_credit: string, debit: string, credit: string, closing_debit: string, closing_credit: string}>
     */
    public function trialBalance(?string $from, ?string $to, ?int $branchId = null): Collection
    {
        [$from, $to] = $this->period($from, $to);

        $rows = LedgerEntry::query()
            ->join('ledgers as l', 'l.id', '=', 'ledger_entries.ledger_id')
            ->join('account_groups as g', 'g.id', '=', 'l.account_group_id')
            ->when($branchId !== null, fn (Builder $q) => $q->where('ledger_entries.location_id', $branchId))
            ->where('ledger_entries.entry_date', '<=', $to)
            ->groupBy('ledger_entries.ledger_id', 'l.code', 'l.name', 'l.ledger_type', 'g.code', 'g.name', 'g.nature')
            ->orderBy('g.code')->orderBy('l.name')->orderBy('ledger_entries.ledger_id')
            ->selectRaw('ledger_entries.ledger_id, l.code, l.name as ledger, l.ledger_type, g.code as group_code, g.name as group_name, g.nature,
                SUM(CASE WHEN ledger_entries.entry_date < ? OR ledger_entries.is_opening = 1 THEN ledger_entries.debit - ledger_entries.credit ELSE 0 END) as opening,
                SUM(CASE WHEN ledger_entries.entry_date >= ? AND ledger_entries.is_opening = 0 THEN ledger_entries.debit ELSE 0 END) as period_debit,
                SUM(CASE WHEN ledger_entries.entry_date >= ? AND ledger_entries.is_opening = 0 THEN ledger_entries.credit ELSE 0 END) as period_credit', [$from, $from, $from])
            ->toBase()->get();

        return $rows->map(function (object $r) {
            $opening = bcadd((string) $r->opening, '0', 2);
            $debit = bcadd((string) $r->period_debit, '0', 2);
            $credit = bcadd((string) $r->period_credit, '0', 2);
            $closing = bcsub(bcadd($opening, $debit, 2), $credit, 2);

            return [
                'ledger_id' => (int) $r->ledger_id, 'code' => (string) $r->code, 'ledger' => (string) $r->ledger, 'ledger_type' => (string) $r->ledger_type,
                'group_code' => (string) $r->group_code, 'group_name' => (string) $r->group_name, 'nature' => (string) $r->nature,
                'opening_debit' => self::debitPart($opening), 'opening_credit' => self::creditPart($opening),
                'debit' => $debit, 'credit' => $credit,
                'closing_debit' => self::debitPart($closing), 'closing_credit' => self::creditPart($closing),
            ];
        })->filter(fn (array $r) => bccomp($r['opening_debit'], '0', 2) !== 0 || bccomp($r['opening_credit'], '0', 2) !== 0 || bccomp($r['debit'], '0', 2) !== 0 || bccomp($r['credit'], '0', 2) !== 0)
            ->values();
    }

    /**
     * The totals of a trial balance: each column, and whether debits equal credits (they always should — a voucher balances before it is posted).
     *
     * @param  Collection<int, covariant array<string, mixed>>  $rows
     * @return array{opening_debit: string, opening_credit: string, debit: string, credit: string, closing_debit: string, closing_credit: string, balanced: bool}
     */
    public function totals(Collection $rows): array
    {
        $sum = fn (string $key): string => $rows->reduce(fn (string $c, array $r) => bcadd($c, (string) $r[$key], 2), '0.00');
        $t = [];

        foreach (['opening_debit', 'opening_credit', 'debit', 'credit', 'closing_debit', 'closing_credit'] as $key) {
            $t[$key] = $sum($key);
        }

        return $t + ['balanced' => bccomp($t['closing_debit'], $t['closing_credit'], 2) === 0 && bccomp($t['debit'], $t['credit'], 2) === 0];
    }

    /**
     * One account's statement: the opening balance, every entry of the period with what it was against and the running balance, and the closing balance.
     *
     * @return array{opening: string, debit: string, credit: string, closing: string,
     *     rows: list<array{entry_date: string, voucher_id: int, voucher_number: string, voucher_type: string, particulars: string, narration: string|null, debit: string, credit: string, balance: string}>}
     */
    public function statement(int $ledgerId, ?string $from, ?string $to, ?int $branchId = null): array
    {
        [$from, $to] = $this->period($from, $to);

        $base = fn () => LedgerEntry::query()->where('ledger_entries.ledger_id', $ledgerId)
            ->when($branchId !== null, fn (Builder $q) => $q->where('ledger_entries.location_id', $branchId));

        $before = $base()->where(fn (Builder $q) => $q->where('ledger_entries.entry_date', '<', $from)->orWhere('ledger_entries.is_opening', true))
            ->toBase()->selectRaw('COALESCE(SUM(ledger_entries.debit - ledger_entries.credit), 0) as v')->first();
        $opening = bcadd((string) ($before->v ?? '0'), '0', 2);

        $entries = $base()->where('ledger_entries.is_opening', false)->whereBetween('ledger_entries.entry_date', [$from, $to])
            ->orderBy('ledger_entries.entry_date')->orderBy('ledger_entries.voucher_id')->orderBy('ledger_entries.id')
            ->toBase()->get(['ledger_entries.id', 'ledger_entries.entry_date', 'ledger_entries.voucher_id', 'ledger_entries.voucher_number', 'ledger_entries.voucher_type', 'ledger_entries.narration', 'ledger_entries.debit', 'ledger_entries.credit']);

        // what each voucher was against: the other accounts on it
        $against = $entries->isEmpty() ? collect() : DB::table('ledger_entries as e')->join('ledgers as l', 'l.id', '=', 'e.ledger_id')
            ->whereIn('e.voucher_id', $entries->pluck('voucher_id')->unique()->values()->all())->where('e.ledger_id', '<>', $ledgerId)
            ->groupBy('e.voucher_id')->selectRaw("e.voucher_id, GROUP_CONCAT(DISTINCT l.name ORDER BY l.name SEPARATOR ', ') as names")->pluck('names', 'voucher_id');

        $balance = $opening;
        $debit = $credit = '0.00';
        $rows = [];

        foreach ($entries as $e) {
            $balance = bcsub(bcadd($balance, (string) $e->debit, 2), (string) $e->credit, 2);
            $debit = bcadd($debit, (string) $e->debit, 2);
            $credit = bcadd($credit, (string) $e->credit, 2);
            $rows[] = [
                'entry_date' => (string) $e->entry_date, 'voucher_id' => (int) $e->voucher_id, 'voucher_number' => (string) $e->voucher_number,
                'voucher_type' => VoucherType::tryFrom((string) $e->voucher_type)?->label() ?? (string) $e->voucher_type,
                'particulars' => (string) ($against[$e->voucher_id] ?? ''), 'narration' => $e->narration,
                'debit' => bcadd((string) $e->debit, '0', 2), 'credit' => bcadd((string) $e->credit, '0', 2), 'balance' => $balance,
            ];
        }

        return ['opening' => $opening, 'debit' => $debit, 'credit' => $credit, 'closing' => $balance, 'rows' => $rows];
    }

    /**
     * The day book: every entry of the period, voucher by voucher, with its account and branch — a query (a register can be long; exports read it page by page).
     *
     * @return Builder<LedgerEntry>
     */
    public function dayBook(?string $from, ?string $to, ?int $branchId = null, ?string $type = null): Builder
    {
        [$from, $to] = $this->period($from, $to);
        $labels = collect(VoucherType::cases())->map(fn (VoucherType $t) => "WHEN '{$t->value}' THEN '".$t->label()."'")->implode(' ');

        return LedgerEntry::query()
            ->join('ledgers as l', 'l.id', '=', 'ledger_entries.ledger_id')
            ->join('locations as b', 'b.id', '=', 'ledger_entries.location_id')
            ->when($branchId !== null, fn (Builder $q) => $q->where('ledger_entries.location_id', $branchId))
            ->when($type !== null, fn (Builder $q) => $q->where('ledger_entries.voucher_type', $type))
            ->whereBetween('ledger_entries.entry_date', [$from, $to])
            ->orderBy('ledger_entries.entry_date')->orderBy('ledger_entries.voucher_id')->orderBy('ledger_entries.id')
            ->select(['ledger_entries.id', 'ledger_entries.entry_date', 'ledger_entries.voucher_id', 'ledger_entries.voucher_number', 'ledger_entries.debit', 'ledger_entries.credit', 'ledger_entries.narration'])
            ->selectRaw("CASE ledger_entries.voucher_type {$labels} ELSE ledger_entries.voucher_type END as type_label, b.name as branch, l.name as account_name");
    }

    /** A signed balance as "12,500.00 Dr" / "Cr" (zero has no side). */
    public static function sided(string $signed): string
    {
        $cmp = bccomp($signed, '0', 2);

        return Format::number(ltrim($signed, '-'), 2).($cmp > 0 ? ' Dr' : ($cmp < 0 ? ' Cr' : ''));
    }

    public static function debitPart(string $signed): string
    {
        return bccomp($signed, '0', 2) > 0 ? bcadd($signed, '0', 2) : '0.00';
    }

    public static function creditPart(string $signed): string
    {
        return bccomp($signed, '0', 2) < 0 ? bcmul($signed, '-1', 2) : '0.00';
    }

    /** @return array{0: string, 1: string} the first and last day asked for (no first day: from the beginning; no last day: today) */
    private function period(?string $from, ?string $to): array
    {
        return [$from ?? '1900-01-01', $to ?? now()->toDateString()];
    }
}
