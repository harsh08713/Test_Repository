<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Services\Outstanding;
use App\Modules\Reports\Reports\Concerns\ReadsOutstanding;
use App\Modules\Reports\Support\ReportColumn;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** Every open bill (A2) — what is still due on each, its due date and days overdue — from `Outstanding::bills()` only, at the person's branches. */
final class OutstandingBills extends Report
{
    use ReadsOutstanding;

    public function key(): string
    {
        return 'bills-outstanding';
    }

    public function title(): string
    {
        return 'Bills outstanding';
    }

    public function description(): string
    {
        return 'Every open bill of customers or suppliers with what is still due on it, its due date and days overdue, branch and salesperson.';
    }

    public function group(): string
    {
        return 'Accounts';
    }

    public function permission(): string
    {
        return 'outstanding.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'person', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'As on (the last day)';
    }

    public function choiceLabel(): string
    {
        return 'Side';
    }

    public function choices(): array
    {
        return $this->sideChoices();
    }

    public function defaultChoice(): string
    {
        return Bill::RECEIVABLE;
    }

    public function startsOnThisMonth(): bool
    {
        return false;
    }

    public function note(): string
    {
        return 'Open bills as on the last day of the period (today when none). Money on account is not taken off a bill until it is set against it. '
            .'Suppliers’ bills only for people who see the books; the salesperson filter applies to customers’ bills.';
    }

    public function columns(): array
    {
        return [
            new ReportColumn('party', 'Party'),
            new ReportColumn('bill_number', 'Bill'),
            new ReportColumn('bill_date', 'Dated', ReportColumn::DATE),
            new ReportColumn('due_date', 'Due', ReportColumn::DATE),
            new ReportColumn('branch', 'Branch'),
            new ReportColumn('salesperson', 'Salesperson'),
            new ReportColumn('amount', 'Amount', ReportColumn::MONEY),
            new ReportColumn('settled', 'Settled', ReportColumn::MONEY),
            new ReportColumn('outstanding', 'Due now', ReportColumn::MONEY),
            new ReportColumn('days_overdue', 'Days overdue', ReportColumn::NUMBER),
        ];
    }

    public function query(ReportInput $input, User $user): QueryBuilder
    {
        [$companyId, $reach] = $this->reach($user);
        $side = $this->sideFor($input, $user);

        return app(Outstanding::class)->bills($companyId, $side, $this->asOn($input), $reach, array_filter([
            'location_id' => $input->branch,
            'salesperson_id' => $side === Bill::RECEIVABLE ? $input->person : null,
        ], fn ($v) => $v !== null))
            ->leftJoin('locations as loc', 'loc.id', '=', 'bills.location_id')
            ->leftJoin('users as sp', 'sp.id', '=', 'bills.salesperson_id')
            ->addSelect('loc.name as branch', 'sp.name as salesperson');
    }
}
