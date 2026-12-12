<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Sales\Models\GstDocument;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesOrderAccess;
use App\Modules\Shared\Rules\Gstin;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Where each issued invoice stands with GST: whether it needs an e-invoice (a registered buyer) and has its IRN, and whether it has an e-way bill. Restricted to the invoices the person may see
 * (`SalesOrderAccess::restrictInvoices`). Read only.
 */
final class GstFilingStatus extends Report
{
    public function key(): string
    {
        return 'gst-filing-status';
    }

    public function title(): string
    {
        return 'GST e-invoice and e-way bill status';
    }

    public function description(): string
    {
        return 'Issued invoices with whether each needs an e-invoice and has its IRN, and whether it has an e-way bill — to find what is still to be filed.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function permission(): string
    {
        return 'sales_invoice.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Invoice date';
    }

    public function choiceLabel(): string
    {
        return 'Show';
    }

    public function choices(): array
    {
        return ['missing_irn' => 'Needs an IRN and has none', 'all' => 'Every issued invoice'];
    }

    public function defaultChoice(): string
    {
        return 'missing_irn';
    }

    public function note(): string
    {
        return 'An e-invoice is needed for an invoice to a registered buyer (a GSTIN on the invoice). “File made” means the file was made here but no IRN or e-way bill number has been recorded yet.';
    }

    public function columns(): array
    {
        return [
            new C('invoice_number', 'Invoice'), new C('invoice_date', 'Date', C::DATE), new C('party_name', 'Customer'), new C('customer_gstin', 'GSTIN'), new C('grand_total', 'Value', C::MONEY),
            new C('einvoice', 'E-invoice'), new C('irn', 'IRN'), new C('ewaybill', 'E-way bill'), new C('ewb_no', 'E-way bill no.'),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $query = app(SalesOrderAccess::class)->restrictInvoices(SalesInvoice::query(), $user)->where('status', 'issued')
            ->when($input->branch !== null, fn ($q) => $q->where('location_id', $input->branch))
            ->orderBy('invoice_date')->orderBy('id');
        $this->between($query, 'invoice_date', $input);
        $invoices = $query->get(['id', 'invoice_number', 'invoice_date', 'party_name', 'customer_gstin', 'grand_total']);

        $live = GstDocument::query()->whereIn('sales_invoice_id', $invoices->pluck('id')->all())->where('state', '<>', 'cancelled')->get()->groupBy('sales_invoice_id');
        $onlyMissing = ($input->choice ?? $this->defaultChoice()) === 'missing_irn';
        $label = fn (?GstDocument $d): string => match ($d?->state) {
            'registered' => 'Registered', 'prepared' => 'File made', default => 'Not made'
        };

        return $invoices->map(function (SalesInvoice $invoice) use ($live, $label): stdClass {
            $docs = $live->get($invoice->id, collect())->keyBy('kind');
            $b2b = Gstin::isValid((string) $invoice->customer_gstin);

            return $this->asRow([
                'invoice_number' => $invoice->invoice_number, 'invoice_date' => $invoice->invoice_date->toDateString(), 'party_name' => $invoice->party_name, 'customer_gstin' => $invoice->customer_gstin,
                'grand_total' => (string) $invoice->grand_total, 'b2b' => $b2b,
                'einvoice' => $b2b ? $label($docs->get('einvoice')) : 'Not needed (no GSTIN)', 'irn' => $docs->get('einvoice')?->irn,
                'ewaybill' => $label($docs->get('ewaybill')), 'ewb_no' => $docs->get('ewaybill')?->ewb_no,
            ]);
        })->filter(fn (stdClass $r): bool => ! $onlyMissing || ($r->b2b && $r->einvoice !== 'Registered'))->values();
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->collection(new ReportInput($input->from, $input->to, $input->branch, choice: 'all'), $user);

        return [
            'Invoices' => number_format($rows->count()),
            'Need an IRN' => number_format($rows->where('b2b', true)->count()),
            'IRN still missing' => number_format($rows->filter(fn (stdClass $r): bool => $r->b2b && $r->einvoice !== 'Registered')->count()),
            'With an e-way bill number' => number_format($rows->where('ewaybill', 'Registered')->count()),
        ];
    }
}
