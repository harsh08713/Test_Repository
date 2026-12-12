<?php

namespace App\Modules\Sales\Http\Livewire\Invoices;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Sales\Models\GstDocument;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\Gst\EInvoicePayload;
use App\Modules\Sales\Services\Gst\EWayBillPayload;
use App\Modules\Sales\Services\Gst\GstFilingService;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The GST e-invoice and e-way bill of one invoice: whether the invoice is ready for each (and every reason it is not), making the file for the portal, recording what the portal answered
 * (IRN and acknowledgement; e-way bill number and validity), and cancelling. Seeing it needs the invoice; doing anything needs `sales_invoice.gst_file`.
 */
#[Title('GST e-invoice and e-way bill')]
class SalesInvoiceGst extends Component
{
    #[Locked]
    public int $invoiceId = 0;

    public string $distance = '';

    public string $mode = '1';

    public string $vehicleNo = '';

    public string $transporterId = '';

    public string $transporterName = '';

    public string $transportDocNo = '';

    public string $transportDocDate = '';

    public string $irn = '';

    public string $ackNo = '';

    public string $ackDate = '';

    public string $signedQr = '';

    public string $ewbNo = '';

    public string $ewbDate = '';

    public string $validUntil = '';

    public string $cancelKind = '';

    public string $cancelReason = '';

    public function mount(SalesInvoice $invoice): void
    {
        Gate::authorize('view', $invoice);
        $this->invoiceId = $invoice->id;
    }

    private function invoice(): SalesInvoice
    {
        $invoice = SalesInvoice::query()->findOrFail($this->invoiceId);
        Gate::authorize('view', $invoice);

        return $invoice;
    }

    private function authorizeFiling(): void
    {
        abort_unless(Auth::user()?->can('sales_invoice.gst_file') === true, 403);
    }

    /** @return array<string, string> */
    private function transport(): array
    {
        return [
            'distance' => trim($this->distance) === '' ? '0' : $this->distance, 'mode' => $this->mode,   // blank: the portal works the distance out from the PIN codes
            'vehicle_no' => $this->vehicleNo, 'transporter_id' => $this->transporterId,
            'transporter_name' => $this->transporterName, 'doc_no' => $this->transportDocNo, 'doc_date' => $this->transportDocDate,
        ];
    }

    public function prepareEinvoice(GstFilingService $service): void
    {
        $this->authorizeFiling();
        $this->run(fn () => $service->prepare($this->invoice(), 'einvoice', [], Auth::user()), 'The e-invoice file is ready: download it and upload it on the e-invoice portal, then record the IRN here.');
    }

    public function prepareEwaybill(GstFilingService $service): void
    {
        $this->authorizeFiling();
        $this->run(fn () => $service->prepare($this->invoice(), 'ewaybill', $this->transport(), Auth::user()), 'The e-way bill file is ready: download it and upload it on the e-way bill portal, then record its number here.');
    }

    public function registerEinvoice(GstFilingService $service): void
    {
        $this->authorizeFiling();
        $doc = $service->live($this->invoice(), 'einvoice');

        if ($doc !== null && $this->run(fn () => $service->register($doc, ['irn' => $this->irn, 'ack_no' => $this->ackNo, 'ack_date' => $this->ackDate, 'signed_qr' => $this->signedQr], Auth::user()), 'The IRN is recorded.')) {
            $this->irn = $this->ackNo = $this->ackDate = $this->signedQr = '';
        }
    }

    public function recordSignedQr(GstFilingService $service): void
    {
        $this->authorizeFiling();
        $doc = $service->live($this->invoice(), 'einvoice');

        if ($doc !== null && $this->run(fn () => $service->addSignedQr($doc, $this->signedQr, Auth::user()), 'The signed QR code is recorded; it is printed on the invoice.')) {
            $this->signedQr = '';
        }
    }

    public function registerEwaybill(GstFilingService $service): void
    {
        $this->authorizeFiling();
        $doc = $service->live($this->invoice(), 'ewaybill');

        if ($doc !== null && $this->run(fn () => $service->register($doc, ['ewb_no' => $this->ewbNo, 'ewb_date' => $this->ewbDate, 'valid_until' => $this->validUntil], Auth::user()), 'The e-way bill number is recorded.')) {
            $this->ewbNo = $this->ewbDate = $this->validUntil = '';
        }
    }

    public function askToCancel(string $kind): void
    {
        $this->authorizeFiling();
        $this->cancelKind = array_key_exists($kind, GstDocument::KINDS) ? $kind : '';
        $this->cancelReason = '';
        $this->resetErrorBag();
    }

    public function keepDocument(): void
    {
        $this->cancelKind = '';
        $this->resetErrorBag();
    }

    public function cancelDocument(GstFilingService $service): void
    {
        $this->authorizeFiling();
        $doc = $this->cancelKind === '' ? null : $service->live($this->invoice(), $this->cancelKind);

        if ($doc !== null && $this->run(fn () => $service->cancel($doc, $this->cancelReason, Auth::user()), GstDocument::KINDS[$doc->kind].' cancelled.', 'cancelReason')) {
            $this->cancelKind = '';
        }
    }

    private function run(Closure $call, string $done, ?string $reasonField = null): bool
    {
        $this->resetErrorBag();

        try {
            $call();
        } catch (ValidationException $e) {
            $errors = $e->errors();

            if ($reasonField !== null && isset($errors['reason'])) {
                $errors[$reasonField] = $errors['reason'];
            }

            $this->setErrorBag($errors);

            return false;
        } catch (FieldRuleException $e) {
            $this->addError('workflow', $e->getMessage());

            return false;
        }

        session()->flash('status', $done);

        return true;
    }

    public function render(GstFilingService $service, EInvoicePayload $einvoice, EWayBillPayload $ewaybill): View
    {
        $invoice = $this->invoice();

        return view('sales.invoices.gst', [
            'invoice' => $invoice,
            'einvoiceCheck' => $einvoice->build($invoice),
            'ewaybillCheck' => $ewaybill->build($invoice, $this->transport()),
            'liveEinvoice' => $service->live($invoice, 'einvoice'), 'liveEwaybill' => $service->live($invoice, 'ewaybill'),
            'documents' => GstDocument::query()->with(['preparer:id,name', 'registrar:id,name'])->where('sales_invoice_id', $invoice->id)->orderByDesc('id')->get(),
            'modes' => EWayBillPayload::MODES, 'kinds' => GstDocument::KINDS, 'states' => GstDocument::STATES,
            'canFile' => Auth::user()?->can('sales_invoice.gst_file') === true,
        ]);
    }
}
