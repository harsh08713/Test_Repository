<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Accounting\Services\BookFigures;
use App\Modules\Reports\Support\ReportColumn;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Support\Format;
use Illuminate\Support\Collection;

/** The trial balance (A1): every account with its opening, the period's debits and credits, and its closing balance — from BookFigures only. */
final class TrialBalanceReport extends Report
{
    public function key(): string
    {
        return 'trial-balance';
    }

    public function title(): string
    {
        return 'Trial balance';
    }

    public function description(): string
    {
        return 'Every account in the books with its opening balance, the debits and credits of the period and its closing balance, by group. Debits equal credits.';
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
        return ['date', 'branch'];
    }

    public function dateLabel(): string
    {
        return 'Period';
    }

    public function startsOnThisMonth(): bool
    {
        return false;
    }

    public function note(): string
    {
        return 'From posted vouchers only. Opening = everything before the first day of the period, and the opening balances. No first day: from the beginning of the books; no last day: up to today. '
            .'Income and expense accounts run on until a year is closed (final accounts, A4).';
    }

    public function columns(): array
    {
        return [
            new ReportColumn('group_name', 'Group'),
            new ReportColumn('code', 'Code'),
            new ReportColumn('ledger', 'Account'),
            new ReportColumn('opening_debit', 'Opening Dr', ReportColumn::MONEY),
            new ReportColumn('opening_credit', 'Opening Cr', ReportColumn::MONEY),
            new ReportColumn('debit', 'Debits', ReportColumn::MONEY),
            new ReportColumn('credit', 'Credits', ReportColumn::MONEY),
            new ReportColumn('closing_debit', 'Closing Dr', ReportColumn::MONEY),
            new ReportColumn('closing_credit', 'Closing Cr', ReportColumn::MONEY),
        ];
    }

    public function collection(ReportInput $input, User $user): Collection
    {
        return app(BookFigures::class)->trialBalance($input->from, $input->to, $input->branch)->map(fn (array $r) => $this->asRow($r));
    }

    public function summary(ReportInput $input, User $user): array
    {
        $books = app(BookFigures::class);
        $t = $books->totals($books->trialBalance($input->from, $input->to, $input->branch));

        return [
            'Debits' => '₹ '.Format::number($t['debit'], 2),
            'Credits' => '₹ '.Format::number($t['credit'], 2),
            'Closing Dr' => '₹ '.Format::number($t['closing_debit'], 2),
            'Closing Cr' => '₹ '.Format::number($t['closing_credit'], 2),
            'Balanced' => $t['balanced'] ? 'Yes' : 'NO — tell the administrator',
        ];
    }
}
