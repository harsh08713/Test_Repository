<?php

namespace App\Modules\Delivery\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Services\ShipmentFigures;
use App\Modules\Delivery\Services\ShipmentService;
use App\Modules\Shared\Models\ActivityLog;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One shipment: where it goes, who carries it (and its own tracking page), its journey step by step, the delivery (who received it, when, where the phone was), how
 * long it took and whether it was on time; the office records the next step here. ShipmentService checks every step again.
 */
#[Title('Shipment')]
class ShipmentShow extends Component
{
    #[Locked]
    public int $shipmentId = 0;

    /** @var array<string, string> */
    public array $step = [];

    #[Locked]
    public string $stepKey = '';

    #[Locked]
    public bool $cancelling = false;

    public string $cancelReason = '';

    public function mount(Shipment $shipment): void
    {
        Gate::authorize('view', $shipment);

        $this->shipmentId = $shipment->id;
        $this->freshStep();
    }

    #[Computed]
    public function shipmentModel(): Shipment
    {
        $shipment = Shipment::query()->with(['carrier', 'location:id,name', 'invoice:id,invoice_number,invoice_date', 'driver:id,name', 'events.recorder:id,name', 'maker:id,name'])->findOrFail($this->shipmentId);
        Gate::authorize('view', $shipment);

        return $shipment;
    }

    private function freshStep(): void
    {
        $this->step = ['status' => '', 'occurred_at' => now()->format('Y-m-d\TH:i'), 'location' => '', 'remarks' => '', 'received_by' => ''];
        $this->stepKey = (string) Str::uuid();
    }

    public function recordStep(ShipmentService $service): void
    {
        $shipment = $this->shipmentModel();
        Gate::authorize('track', $shipment);
        $this->resetErrorBag();

        try {
            $service->track($shipment, $this->step + ['entry_key' => $this->stepKey], Auth::user());
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->messages() as $key => $messages) {
                $this->addError('step.'.$key, $messages[0]);
            }

            return;
        } catch (FieldRuleException $e) {
            $this->addError('workflow', $e->getMessage());

            return;
        }

        session()->flash('status', 'Recorded: '.(Shipment::STATUSES[$this->step['status']] ?? $this->step['status']).'.');
        $this->redirectRoute('delivery.shipments.show', $this->shipmentId, navigate: false);
    }

    public function askCancel(): void
    {
        Gate::authorize('cancel', $this->shipmentModel());
        $this->cancelling = true;
        $this->cancelReason = '';
        $this->resetErrorBag();
    }

    public function dismiss(): void
    {
        $this->cancelling = false;
        $this->resetErrorBag();
    }

    public function confirmCancel(ShipmentService $service): void
    {
        $shipment = $this->shipmentModel();
        Gate::authorize('cancel', $shipment);
        $this->resetErrorBag();

        try {
            $service->cancel($shipment, $this->cancelReason, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('workflow', $e->getMessage());
            $this->cancelling = false;

            return;
        }

        session()->flash('status', 'The shipment is cancelled.');
        $this->redirectRoute('delivery.shipments.show', $this->shipmentId, navigate: false);
    }

    public function render(ShipmentFigures $figures): View
    {
        $shipment = $this->shipmentModel();
        $user = Auth::user();
        $office = $user->can('shipment.edit') && ($user->can('shipment.view') || $user->can('shipment.view_all'));
        $delivered = $shipment->events->last(fn ($e) => $e->status === 'delivered');

        return view('delivery.shipment-show', [
            'shipment' => $shipment,
            'trackingLink' => $shipment->carrier?->trackingLink($shipment->tracking_number),
            'took' => $figures->took($shipment),
            'onTime' => $figures->onTime($shipment),
            'daysLate' => $figures->daysLate($shipment, now()),
            'deliveryEvent' => $delivered,
            'canTrack' => Gate::allows('track', $shipment),
            'steps' => array_intersect_key(Shipment::STATUSES, array_flip($office ? ShipmentService::STEPS : ShipmentService::DRIVER_STEPS)),
            'canEdit' => Gate::allows('update', $shipment),
            'canCancel' => Gate::allows('cancel', $shipment),
            'canSeeInvoice' => $user->can('sales_invoice.view'),
            'history' => Gate::allows('viewAudit', $shipment)
                ? ActivityLog::query()->with('causer')->where('subject_type', $shipment->getMorphClass())->where('subject_id', $shipment->id)->latest('id')->limit(30)->get()
                : collect(),
        ]);
    }
}
