<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\JobWork\Services\JobWorkFigures;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Support\Collection;
use stdClass;

/**
 * The company's material that is out with job workers now, item by item, with how long it has been away and the day it is due back (the GST one-year rule for inputs, `job_work.return_days`).
 * `JobWorkFigures`' own figures: what is "with the job worker" is sent less used, returned and lost.
 */
final class MaterialAtJobWorkers extends Report
{
    /** @var array<string, array{0: int, 1: int|null}> label => [from day, to day] */
    private const BANDS = ['Up to 90 days' => [0, 90], '91–180 days' => [91, 180], '181–365 days' => [181, 365], 'Over a year' => [366, null]];

    public function key(): string
    {
        return 'material-at-job-workers';
    }

    public function title(): string
    {
        return 'Material at job workers';
    }

    public function description(): string
    {
        return 'Our material that is with job workers now: the item, quantity and value, when it was first sent, how long it has been away, the day it is due back and whether that has passed.';
    }

    public function group(): string
    {
        return 'Production';
    }

    public function permission(): string
    {
        return 'job_work.view';
    }

    public function filters(): array
    {
        return ['branch'];
    }

    public function startsOnThisMonth(): bool
    {
        return false;
    }

    public function note(): string
    {
        return 'As it stands now, valued at what the material cost when it was sent. Inputs sent for job work are due back within a year (the company setting "job work: days to bring material back"); past that, GST treats them as supplied to the job worker.';
    }

    public function columns(): array
    {
        return [
            new C('supplier_name', 'Job worker'), new C('order_number', 'Order'), new C('branch', 'Branch'), new C('item_name', 'Item'), new C('quantity', 'Quantity'), new C('value', 'Value', C::MONEY),
            new C('first_sent_at', 'First sent', C::DATE), new C('days_out', 'Days away', C::NUMBER), new C('band', 'Age'), new C('due_back_by', 'Due back by', C::DATE), new C('overdue', 'Overdue'),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $figures = app(JobWorkFigures::class);
        $rows = [];

        foreach (JobWorkOrder::query()->with('location:id,name')->where('state', 'sent')->when($input->branch !== null, fn ($q) => $q->where('location_id', $input->branch))
            ->orderBy('supplier_name')->orderBy('order_date')->orderBy('id')->get() as $order) {
            $f = $figures->forOrder($order);

            foreach ($f['lines'] as $l) {
                if (bccomp($l['with_worker'], '0', 3) <= 0) {
                    continue;
                }

                $rows[] = $this->asRow([
                    'supplier_name' => $order->supplier_name, 'order_number' => $order->order_number, 'branch' => $order->location?->name, 'item_name' => $l['item_name'],
                    'quantity' => $this->plain($l['with_worker']), 'value' => $l['with_worker_value'], 'first_sent_at' => $f['first_sent_at'], 'days_out' => $f['days_out'],
                    'band' => $this->band($f['days_out']), 'due_back_by' => $f['due_back_by'], 'overdue' => $f['overdue'] ? 'Yes' : '',
                ]);
            }
        }

        return collect($rows);
    }

    private function band(?int $days): string
    {
        foreach (self::BANDS as $label => [$from, $to]) {
            if ($days !== null && $days >= $from && ($to === null || $days <= $to)) {
                return $label;
            }
        }

        return '';
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->collection($input, $user);

        return [
            'Items away' => number_format($rows->count()),
            'Value away (₹)' => number_format((float) $rows->reduce(fn (string $c, stdClass $r): string => bcadd($c, (string) $r->value, 2), '0.00'), 2),
            'Overdue (₹)' => number_format((float) $rows->where('overdue', 'Yes')->reduce(fn (string $c, stdClass $r): string => bcadd($c, (string) $r->value, 2), '0.00'), 2),
        ];
    }
}
