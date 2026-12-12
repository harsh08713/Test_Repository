<?php

namespace App\Modules\Sales\Http\Livewire\Invoices;

use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\CRM\Http\Livewire\Concerns\ScopesToPeople;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Services\ShipmentAccess;
use App\Modules\Sales\Models\GstDocument;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Shared\Models\ActivityLog;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/** One sales invoice, read only: what was invoiced, to whom, at which prices and tax, with the order it came from. */
#[Title('Sales invoice')]
class SalesInvoiceShow extends Component
{
    use ScopesToPeople;

    #[Locked]
    public int $invoiceId = 0;

    public function mount(SalesInvoice $invoice): void
    {
        Gate::authorize('view', $invoice);

        $this->invoiceId = $invoice->id;
    }

    public function render(): View
    {
        $invoice = SalesInvoice::query()
            ->with(['order', 'customer', 'owner:id,name', 'location:id,name,code', 'placeOfSupply:id,name,gst_code', 'priceList:id,name', 'items.unit:id,code,name'])
            ->findOrFail($this->invoiceId);
        Gate::authorize('view', $invoice);

        return view('sales.invoices.show', [
            'invoice' => $invoice,
            'canViewOrder' => $invoice->order !== null && Gate::allows('view', $invoice->order),
            'canViewCustomer' => Gate::allows('view', $invoice->customer),
            'canDownload' => Gate::allows('download', $invoice),
            'canReturn' => Gate::allows('makeFor', [SalesReturn::class, $invoice]),
            // what the portal gave (IRN, e-way bill number); the files themselves are on the GST page
            'gst' => GstDocument::query()->where('sales_invoice_id', $invoice->id)->where('state', 'registered')->get()->keyBy('kind'),
            // only the returns this person may open; a count shown to someone who cannot open them would give them away
            'returns' => SalesReturn::query()->where('sales_invoice_id', $invoice->id)->orderByDesc('id')->get()->filter(fn (SalesReturn $r) => Gate::allows('view', $r)),
            // its shipments, only for someone who may see shipments (ShipmentAccess); booking another needs shipment.create
            'shipments' => Gate::allows('viewAny', Shipment::class)
                ? app(ShipmentAccess::class)->restrict(Shipment::query(), Auth::user())->with('carrier:id,name')->where('sales_invoice_id', $invoice->id)->orderBy('id')->get()
                : collect(),
            // the vouchers that put it in the books (made automatically, A3), only those this person may open
            'books' => Voucher::query()->where('source_type', SalesPosting::INVOICE)->where('source_id', $invoice->id)->orderBy('id')->get()->filter(fn (Voucher $v) => Gate::allows('view', $v))->values(),
            'canShip' => ! $invoice->isCancelled() && app(ShipmentAccess::class)->ships(Auth::user(), $invoice),
            'history' => Gate::allows('viewAudit', $invoice)
                ? ActivityLog::query()->with('causer')->where('subject_type', $invoice->getMorphClass())->where('subject_id', $invoice->id)->latest('id')->limit(30)->get()
                : collect(),
        ]);
    }
}
