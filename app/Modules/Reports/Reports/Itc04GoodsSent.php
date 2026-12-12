<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\JobWork\Services\Itc04Statement;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Support\FinancialYear;
use Illuminate\Support\Collection;
use stdClass;

/** ITC-04 Table 4: inputs sent to job workers in the period, challan line by challan line — `Itc04Statement`'s own figures. */
final class Itc04GoodsSent extends Report
{
    public function key(): string
    {
        return 'itc04-goods-sent';
    }

    public function title(): string
    {
        return 'ITC-04: goods sent for job work (Table 4)';
    }

    public function description(): string
    {
        return 'Every challan line of material sent to a job worker in the period: the job worker’s GSTIN or state, the challan, the item, HSN, UQC, quantity, taxable value and the tax rates — Table 4 of GST ITC-04.';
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
        return 'Challan date';
    }

    public function startsOnThisMonth(): bool
    {
        return false;
    }

    public function note(): string
    {
        return 'The working for the form, not the portal’s upload file (make that with the GST offline tool). Without dates it covers this financial year so far. Values are what the material cost when it was sent; the rates are the item’s GST rate — IGST when the job worker is in another state, CGST and SGST when in the same one. No tax is paid on goods sent for job work (section 143).';
    }

    public function columns(): array
    {
        return [
            new C('worker_gstin', 'GSTIN of job worker'), new C('worker_state', 'State (if not registered)'), new C('worker', 'Job worker'), new C('challan_no', 'Challan number'),
            new C('challan_date', 'Challan date', C::DATE), new C('goods_type', 'Type of goods'), new C('item_name', 'Description of goods'), new C('hsn', 'HSN'), new C('uqc', 'UQC'),
            new C('quantity', 'Quantity'), new C('taxable_value', 'Taxable value', C::MONEY), new C('igst_rate', 'IGST %'), new C('cgst_rate', 'CGST %'), new C('sgst_rate', 'SGST %'),
            new C('order_number', 'Job work order'), new C('branch', 'Branch'),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        [$from, $to] = self::dates($input);

        return collect(app(Itc04Statement::class)->build($from, $to, $input->branch)['sent'])
            ->map(fn (array $r) => $this->asRow([...$r, 'quantity' => $this->plain($r['quantity'])]));
    }

    public function summary(ReportInput $input, User $user): array
    {
        [$from, $to] = self::dates($input);
        $s = app(Itc04Statement::class)->build($from, $to, $input->branch);

        return ['Challan lines' => number_format($s['totals']['sent_lines']), 'Taxable value (₹)' => number_format((float) $s['totals']['sent_value'], 2), 'Things to put right' => number_format(count($s['problems']))];
    }

    /** @return array{0: string, 1: string} the period asked for, or this financial year so far */
    public static function dates(ReportInput $input): array
    {
        $start = FinancialYear::startYear(now());

        return [$input->from ?? "{$start}-04-01", $input->to ?? now()->toDateString()];
    }
}
