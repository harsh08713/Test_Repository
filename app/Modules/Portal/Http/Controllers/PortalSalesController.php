<?php

namespace App\Modules\Portal\Http\Controllers;

use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Services\PortalAccess;
use App\Modules\Portal\Services\PortalLog;
use App\Modules\Sales\Models\GstDocument;
use App\Modules\Sales\Services\SalesPdf;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The customer's approved orders (with the order acknowledgment) and invoices (with the invoice PDF, and the IRN once an e-invoice is registered). Read-only:
 * the PDFs are the same ones staff download, made from the stored documents only.
 */
class PortalSalesController
{
    public function __construct(private readonly PortalAccess $access, private readonly SalesPdf $pdf, private readonly PortalLog $log) {}

    public function orders(Request $request): View
    {
        return view('portal.orders', ['orders' => $this->access->orders($this->account($request))->orderByDesc('order_date')->orderByDesc('id')->paginate(20)]);
    }

    public function order(Request $request, int $order): View
    {
        $model = $this->access->order($this->account($request), $order);
        $model->load(['items.unit:id,code']);

        return view('portal.order', ['o' => $model, 'invoices' => $this->access->invoices($this->account($request))->where('sales_order_id', $model->id)->orderBy('id')->get()]);
    }

    public function orderPdf(Request $request, int $order): Response
    {
        $account = $this->account($request);
        $model = $this->access->order($account, $order);
        $this->log->record($account, 'downloaded', $model, 'Order acknowledgment '.$model->so_number);

        return $this->download($this->pdf->order($model), $this->pdf->orderFilename($model));
    }

    public function invoices(Request $request): View
    {
        return view('portal.invoices', ['invoices' => $this->access->invoices($this->account($request))->orderByDesc('invoice_date')->orderByDesc('id')->paginate(20)]);
    }

    public function invoice(Request $request, int $invoice): View
    {
        $account = $this->account($request);
        $model = $this->access->invoice($account, $invoice);
        $model->load(['items.unit:id,code']);

        return view('portal.invoice', [
            'i' => $model,
            'shipments' => $this->access->shipments($account, $model),
            'einvoice' => GstDocument::query()->where('sales_invoice_id', $model->id)->where('kind', 'einvoice')->where('state', 'registered')->first(),
        ]);
    }

    public function invoicePdf(Request $request, int $invoice): Response
    {
        $account = $this->account($request);
        $model = $this->access->invoice($account, $invoice);
        $this->log->record($account, 'downloaded', $model, 'Invoice '.$model->invoice_number);

        return $this->download($this->pdf->invoice($model), $this->pdf->invoiceFilename($model));
    }

    private function download(string $content, string $filename): Response
    {
        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function account(Request $request): PortalUser
    {
        $account = $request->user('portal');
        abort_unless($account instanceof PortalUser, 403);

        return $account;
    }
}
