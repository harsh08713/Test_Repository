<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Accounting\Services\BookFigures;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Reports\Support\ReportColumn;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Support\Format;
use Illuminate\Support\Collection;

/**
 * One account's statement (A1) — the ledger, and for a cash or bank account the cash book or bank book: the opening balance, every posted entry of the period
 * with what it was against and the running balance, the closing balance. From BookFigures only.
 */
final class LedgerStatementReport extends Report
{
    public function key(): string
    {
        return 'ledger-statement';
    }

    public function title(): string
    {
        return 'Ledger statement (cash book, bank book)';
    }

    public function description(): string
    {
        return 'One account’s entries with a running balance: choose a customer, supplier or expense ledger — or a cash or bank account for the cash book or bank book.';
    }

    public function group(): string
    {
        return 'Accounts';
    }

    public function permission(): string
    {
        return 'books.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'choice'];
    }

    public function choiceLabel(): string
    {
        return 'Account';
    }

    /** Every ledger of the company that has been approved (cash and bank accounts first: the cash and bank books are the ones asked for most). */
    public function choices(): array
    {
        return Ledger::query()->where('approval_status', 'approved')
            ->orderByRaw("CASE WHEN ledger_type IN ('cash', 'bank') THEN 0 ELSE 1 END")->orderBy('name')->limit(2000)
            ->get(['id', 'name', 'ledger_type'])->mapWithKeys(fn (Ledger $l) => [(string) $l->id => $l->name.' · '.$l->ledger_type->label()])->all();
    }

    public function note(): string
    {
        return 'Choose an account. Posted vouchers only. A balance with Dr is a debit balance (owed to us, or money we hold), with Cr a credit balance.';
    }

    public function columns(): array
    {
        return [
            new ReportColumn('entry_date', 'Date', ReportColumn::DATE),
            new ReportColumn('voucher_number', 'Voucher'),
            new ReportColumn('voucher_type', 'Kind'),
            new ReportColumn('particulars', 'Against'),
            new ReportColumn('narration', 'Narration'),
            new ReportColumn('debit', 'Debit', ReportColumn::MONEY),
            new ReportColumn('credit', 'Credit', ReportColumn::MONEY),
            new ReportColumn('balance', 'Balance'),
        ];
    }

    public function collection(ReportInput $input, User $user): Collection
    {
        if ($input->choice === null || ! ctype_digit($input->choice)) {
            return collect();
        }

        $s = app(BookFigures::class)->statement((int) $input->choice, $input->from, $input->to, $input->branch);
        $rows = [$this->asRow(['entry_date' => $input->from, 'voucher_number' => '', 'voucher_type' => '', 'particulars' => 'Opening balance', 'narration' => '', 'debit' => null, 'credit' => null, 'balance' => BookFigures::sided($s['opening'])])];

        foreach ($s['rows'] as $r) {
            $rows[] = $this->asRow([...$r, 'balance' => BookFigures::sided($r['balance'])]);
        }

        $rows[] = $this->asRow(['entry_date' => $input->to ?? now()->toDateString(), 'voucher_number' => '', 'voucher_type' => '', 'particulars' => 'Closing balance', 'narration' => '', 'debit' => $s['debit'], 'credit' => $s['credit'], 'balance' => BookFigures::sided($s['closing'])]);

        return collect($rows);
    }

    public function summary(ReportInput $input, User $user): array
    {
        if ($input->choice === null || ! ctype_digit($input->choice)) {
            return [];
        }

        $s = app(BookFigures::class)->statement((int) $input->choice, $input->from, $input->to, $input->branch);

        return ['Opening' => BookFigures::sided($s['opening']), 'Debits' => '₹ '.Format::number($s['debit'], 2), 'Credits' => '₹ '.Format::number($s['credit'], 2), 'Closing' => BookFigures::sided($s['closing'])];
    }
}
