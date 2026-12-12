<?php

namespace App\Modules\Delivery\Http\Livewire;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Delivery\Models\Carrier;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Services\ShipmentAccess;
use App\Modules\Delivery\Services\ShipmentService;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Book a shipment of an invoice (`?invoice=ID`, or find the invoice here), or correct one that has not left. The address and contact start as the invoice's;
 * ShipmentService checks every value again whatever was sent.
 */
#[Title('Shipment')]
class ShipmentForm extends Component
{
    #[Locked]
    public ?int $shipmentId = null;

    #[Locked]
    public ?int $invoiceId = null;

    public string $invoiceSearch = '';

    /** @var array<string, string> */
    public array $form = [];

    public function mount(?int $editing = null): void
    {
        if ($editing !== null) {
            $shipment = Shipment::query()->findOrFail($editing);
            Gate::authorize('update', $shipment);

            $this->shipmentId = $shipment->id;
            $this->invoiceId = $shipment->sales_invoice_id;
            $this->form = array_map(fn ($v) => $v === null ? '' : (string) $v, $shipment->only([
                'carrier_id', 'tracking_number', 'vehicle_number', 'driver_user_id', 'driver_name', 'driver_phone', 'packages', 'weight_kg', 'declared_value', 'freight_amount',
                'contact_name', 'contact_phone', 'address_line1', 'address_line2', 'city', 'pin_code', 'state_name', 'remarks',
            ])) + ['promised_by' => $shipment->promised_by->toDateString()];

            return;
        }

        abort_unless(Auth::user()->can('shipment.create'), 403);
        $from = (string) request()->query('invoice', '');

        if (ctype_digit($from)) {
            $this->chooseInvoice((int) $from);
        }
    }

    public function chooseInvoice(int $id): void
    {
        if ($this->shipmentId !== null) {
            return;
        }

        $invoice = app(ShipmentAccess::class)->shippableInvoices(Auth::user())->whereKey($id)->first();

        if ($invoice === null) {
            $this->addError('invoice', 'That invoice cannot be sent: it is cancelled, or not one you may ship.');

            return;
        }

        $this->invoiceId = $invoice->id;
        $this->invoiceSearch = '';
        $this->form = app(ShipmentService::class)->defaultsFor($invoice) + ['carrier_id' => '', 'tracking_number' => '', 'vehicle_number' => '', 'driver_user_id' => '',
            'driver_name' => '', 'driver_phone' => '', 'weight_kg' => '', 'freight_amount' => '', 'remarks' => ''];
        $this->resetErrorBag();
    }

    public function changeInvoice(): void
    {
        if ($this->shipmentId === null) {
            $this->invoiceId = null;
            $this->form = [];
        }
    }

    public function save(ShipmentService $service): void
    {
        $this->resetErrorBag();

        try {
            if ($this->shipmentId !== null) {
                $shipment = Shipment::query()->findOrFail($this->shipmentId);
                Gate::authorize('update', $shipment);
                $shipment = $service->update($shipment, $this->form, Auth::user());
            } else {
                $invoice = $this->invoiceId === null ? null : app(ShipmentAccess::class)->shippableInvoices(Auth::user())->whereKey($this->invoiceId)->first();

                if ($invoice === null) {
                    $this->addError('invoice', 'Choose the invoice whose goods go.');

                    return;
                }

                $shipment = $service->create($invoice, $this->form, Auth::user());
            }
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->messages() as $key => $messages) {
                $this->addError('form.'.$key, $messages[0]);
            }

            return;
        } catch (FieldRuleException $e) {
            $this->addError('invoice', $e->getMessage());

            return;
        }

        session()->flash('status', "Shipment {$shipment->shipment_number} booked. Record its progress as it goes.");
        $this->redirectRoute('delivery.shipments.show', $shipment, navigate: false);
    }

    public function render(ShipmentAccess $access): View
    {
        $user = Auth::user();
        $invoice = $this->invoiceId === null ? null : SalesInvoice::query()->with('location:id,name')->find($this->invoiceId);
        $term = trim($this->invoiceSearch);
        $carrier = ctype_digit($this->form['carrier_id'] ?? '') ? Carrier::query()->find((int) $this->form['carrier_id']) : null;
        $companyId = (int) app(TenantContext::class)->activeCompanyId();

        return view('delivery.shipment-form', [
            'invoice' => $invoice,
            'editing' => $this->shipmentId !== null,
            'invoiceResults' => $this->invoiceId !== null || mb_strlen($term) < 2 ? collect() : $access->shippableInvoices($user)
                ->where(fn ($q) => $q->where('invoice_number', 'like', '%'.addcslashes($term, '%_\\').'%')->orWhere('party_name', 'like', '%'.addcslashes($term, '%_\\').'%'))
                ->orderByDesc('invoice_date')->limit(8)->get(['id', 'invoice_number', 'invoice_date', 'party_name', 'grand_total']),
            'carriers' => Carrier::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'kind']),
            'chosenCarrier' => $carrier,
            'drivers' => $carrier?->kind === 'own_fleet'
                ? User::query()->where('is_active', true)->whereIn('id', fn ($q) => $q->from('company_user')->select('user_id')->where('company_id', $companyId))->orderBy('name')->get(['id', 'name'])
                    ->filter(fn (User $u) => $u->can('shipment.deliver'))->values()
                : collect(),
            'earlier' => $invoice === null ? collect() : Shipment::query()->where('sales_invoice_id', $invoice->id)->when($this->shipmentId !== null, fn ($q) => $q->whereKeyNot($this->shipmentId))
                ->orderBy('id')->get(['id', 'shipment_number', 'status', 'packages']),
        ]);
    }
}
