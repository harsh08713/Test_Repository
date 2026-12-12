<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\JobWork\Services\Itc04Statement;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Support\Collection;
use stdClass;

/** ITC-04 Table 5A: inputs received back from job workers in the period, against the original challans — `Itc04Statement`'s own figures. */
final class Itc04GoodsReceived extends Report
{
    public function key(): string
    {
        return 'itc04-goods-received';
    }

    public function title(): string
    {
        return 'ITC-04: goods received back from job work (Table 5A)';
    }

    public function description(): string
    {
        return 'What came back from job workers in the period, input by input against the original challan: used in the processed units received or returned unused, with losses and the nature of the work — Table 5A of GST ITC-04.';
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
        return ['date', 'branch'];
    }

    public function dateLabel(): string
    {
        return 'Received';
    }

    public function startsOnThisMonth(): bool
    {
        return false;
    }

    public function note(): string
    {
        return 'The working for the form, not the portal’s upload file. The job work records know how much of each input an order used, not which challan it came out of, so the oldest material is taken to have come back first (challan by challan). Quantities are of the inputs as sent; losses are what was written off at the job worker.';
    }

    public function columns(): array
    {
        return [
            new C('worker_gstin', 'GSTIN of job worker'), new C('worker_state', 'State (if not registered)'), new C('worker', 'Job worker'), new C('worker_document_no', 'Job worker’s challan'),
            new C('received_date', 'Received', C::DATE), new C('item_name', 'Description of goods'), new C('uqc', 'UQC'), new C('quantity', 'Quantity'), new C('received_as', 'Received as'),
            new C('original_challan_no', 'Original challan'), new C('original_challan_date', 'Original challan date', C::DATE), new C('nature', 'Nature of job work'),
            new C('loss_uqc', 'Losses: UQC'), new C('loss_quantity', 'Losses: quantity'), new C('order_number', 'Job work order'), new C('branch', 'Branch'),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        [$from, $to] = Itc04GoodsSent::dates($input);

        return collect(app(Itc04Statement::class)->build($from, $to, $input->branch)['received'])
            ->map(fn (array $r) => $this->asRow([...$r, 'quantity' => $this->plain($r['quantity']), 'loss_quantity' => $r['loss_quantity'] === null ? null : $this->plain($r['loss_quantity'])]));
    }

    public function summary(ReportInput $input, User $user): array
    {
        [$from, $to] = Itc04GoodsSent::dates($input);
        $s = app(Itc04Statement::class)->build($from, $to, $input->branch);

        return ['Lines received back' => number_format($s['totals']['received_lines']), 'Still out past the time allowed (₹)' => number_format((float) $s['totals']['overdue_value'], 2)];
    }
}
