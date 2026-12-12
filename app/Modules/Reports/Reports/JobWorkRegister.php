<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\JobWork\Services\JobWorkFigures;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Support\Collection;
use stdClass;

/** Every job work order in the period with what came back, the job charges and what is still with the job worker — `JobWorkFigures`' own figures, so the order page and this list agree. */
final class JobWorkRegister extends Report
{
    public function key(): string
    {
        return 'job-work-register';
    }

    public function title(): string
    {
        return 'Job work orders';
    }

    public function description(): string
    {
        return 'Job work orders by date: the job worker, the process, what came back good and rejected, the job charges, and the value still with the job worker.';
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
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Order date';
    }

    public function choiceLabel(): string
    {
        return 'State';
    }

    public function choices(): array
    {
        return JobWorkOrder::STATES;
    }

    public function note(): string
    {
        return 'Quantities are in each item’s base unit. "With the job worker" is valued at what the material cost when it was sent.';
    }

    public function columns(): array
    {
        return [
            new C('order_number', 'Order'), new C('order_date', 'Date', C::DATE), new C('branch', 'Branch'), new C('supplier_name', 'Job worker'), new C('process', 'Process'), new C('output_item_name', 'Comes back as'),
            new C('expected', 'Expected'), new C('good', 'Good'), new C('rejected', 'Rejected'), new C('charges', 'Job charges', C::MONEY), new C('with_worker_value', 'With the job worker', C::MONEY),
            new C('due_back_by', 'Due back by', C::DATE), new C('state_label', 'State'),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $figures = app(JobWorkFigures::class);
        $query = JobWorkOrder::query()->with('location:id,name')
            ->when($input->branch !== null, fn ($q) => $q->where('location_id', $input->branch))
            ->when($input->choice !== null && $input->choice !== '', fn ($q) => $q->where('state', $input->choice))
            ->orderBy('order_date')->orderBy('id');
        $this->between($query, 'order_date', $input);

        return $query->get()->map(function (JobWorkOrder $o) use ($figures): stdClass {
            $f = $figures->forOrder($o);

            return $this->asRow([
                'order_number' => $o->order_number, 'order_date' => $o->order_date->toDateString(), 'branch' => $o->location?->name, 'supplier_name' => $o->supplier_name, 'process' => $o->process,
                'output_item_name' => $o->output_item_name, 'expected' => $this->plain($f['expected']), 'good' => $this->plain($f['good']), 'rejected' => $this->plain($f['rejected']),
                'charges' => $f['charges'], 'with_worker_value' => $f['with_worker_value'], 'due_back_by' => $f['due_back_by'], 'state_label' => JobWorkOrder::STATES[$o->state] ?? $o->state,
            ]);
        })->values();
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->collection($input, $user);

        return [
            'Orders' => number_format($rows->count()),
            'Job charges (₹)' => number_format((float) $rows->reduce(fn (string $c, stdClass $r): string => bcadd($c, (string) $r->charges, 2), '0.00'), 2),
            'With job workers (₹)' => number_format((float) $rows->reduce(fn (string $c, stdClass $r): string => bcadd($c, (string) $r->with_worker_value, 2), '0.00'), 2),
        ];
    }
}
