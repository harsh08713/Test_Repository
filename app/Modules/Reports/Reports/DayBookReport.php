<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Services\BookFigures;
use App\Modules\Reports\Support\ReportColumn;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Support\Format;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/** The day book (A1): every entry posted in the period, voucher by voucher — from BookFigures only. */
final class DayBookReport extends Report
{
    public function key(): string
    {
        return 'day-book';
    }

    public function title(): string
    {
        return 'Day book';
    }

    public function description(): string
    {
        return 'Every entry posted to the books in the period, in date order, voucher by voucher: account, branch, debit and credit.';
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
        return 'Kind of voucher';
    }

    public function choices(): array
    {
        return collect(VoucherType::ordered())->mapWithKeys(fn (VoucherType $t) => [$t->value => $t->label()])->all();
    }

    public function note(): string
    {
        return 'Posted vouchers only: a draft, a voucher waiting for approval or a cancelled one is not in the books.';
    }

    public function columns(): array
    {
        return [
            new ReportColumn('entry_date', 'Date', ReportColumn::DATE),
            new ReportColumn('voucher_number', 'Voucher'),
            new ReportColumn('type_label', 'Kind'),
            new ReportColumn('branch', 'Branch'),
            new ReportColumn('account_name', 'Account'),
            new ReportColumn('debit', 'Debit', ReportColumn::MONEY),
            new ReportColumn('credit', 'Credit', ReportColumn::MONEY),
            new ReportColumn('narration', 'Narration'),
        ];
    }

    public function query(ReportInput $input, User $user): EloquentBuilder
    {
        return app(BookFigures::class)->dayBook($input->from, $input->to, $input->branch, $input->choice);
    }

    public function summary(ReportInput $input, User $user): array
    {
        $t = $this->totals($this->query($input, $user), 'count(*) as entries, COALESCE(SUM(ledger_entries.debit), 0) as debit, COALESCE(SUM(ledger_entries.credit), 0) as credit');

        return ['Entries' => Format::number($t->entries ?? 0, 0), 'Debits' => '₹ '.Format::number($t->debit ?? 0, 2), 'Credits' => '₹ '.Format::number($t->credit ?? 0, 2)];
    }
}
