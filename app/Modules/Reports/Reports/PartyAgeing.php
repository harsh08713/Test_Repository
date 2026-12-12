<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Accounting\Services\Outstanding;
use App\Modules\Reports\Reports\Concerns\ReadsOutstanding;
use App\Modules\Reports\Support\ReportColumn;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Support\Format;
use Illuminate\Support\Collection;
use stdClass;

/** Ageing of what customers owe us or what we owe suppliers (A2), one row per party — from `Outstanding::parties()` only, at the person's branches. */
abstract class PartyAgeing extends Report
{
    use ReadsOutstanding;

    /** receivable | payable */
    abstract protected function side(): string;

    public function group(): string
    {
        return 'Accounts';
    }

    public function permission(): string
    {
        return 'outstanding.view';
    }

    public function dateLabel(): string
    {
        return 'As on (the last day)';
    }

    public function startsOnThisMonth(): bool
    {
        return false;
    }

    public function note(): string
    {
        return 'Bills less what was set against them, as on the last day of the period (today when none; never later). Days overdue count from the due date. '
            .'“On account” is money received or paid and not yet set against a bill; net = outstanding − on account. Only your branches.';
    }

    public function columns(): array
    {
        $columns = [
            new ReportColumn('party_code', 'Code'),
            new ReportColumn('party', 'Party'),
            new ReportColumn('city', 'City'),
            new ReportColumn('state', 'State'),
            new ReportColumn('bills', 'Bills', ReportColumn::NUMBER),
            new ReportColumn('oldest_due', 'Oldest due', ReportColumn::DATE),
        ];

        foreach (Outstanding::BUCKETS as $key => $label) {
            $columns[] = new ReportColumn($key, $label, ReportColumn::MONEY);
        }

        return [...$columns,
            new ReportColumn('outstanding', 'Outstanding', ReportColumn::MONEY),
            new ReportColumn('on_account', 'On account', ReportColumn::MONEY),
            new ReportColumn('net', 'Net', ReportColumn::MONEY),
        ];
    }

    public function collection(ReportInput $input, User $user): Collection
    {
        [$companyId, $reach] = $this->reach($user);

        return app(Outstanding::class)->parties($companyId, $this->side(), $this->asOn($input), $reach, array_filter([
            'location_id' => $input->branch,
            'salesperson_id' => in_array('person', $this->filters(), true) ? $input->person : null,
        ], fn ($v) => $v !== null))->values();
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->collection($input, $user);
        $sum = fn (string $key) => $rows->reduce(fn (string $c, stdClass $r) => bcadd($c, (string) $r->{$key}, 2), '0.00');

        return [
            'Outstanding' => '₹ '.Format::number($sum('outstanding'), 2),
            'Overdue' => '₹ '.Format::number($sum('overdue'), 2),
            'Over 90 days' => '₹ '.Format::number($sum('over90'), 2),
            'On account' => '₹ '.Format::number($sum('on_account'), 2),
            'Net' => '₹ '.Format::number($sum('net'), 2),
        ];
    }
}
