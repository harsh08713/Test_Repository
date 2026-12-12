<?php

namespace App\Modules\Delivery\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Services\ShipmentService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Our own delivery person's day, made for a phone: the deliveries assigned to them that are still on the way, nearest promise first, with the address, a call
 * button, and the steps they record — picked up, out for delivery, could not deliver (why), delivered (to whom). The phone's position is sent with each step when
 * the browser gives it (it needs HTTPS and the person's permission); without it the step is still recorded. ShipmentService decides everything again.
 */
#[Title('My deliveries')]
class MyDeliveries extends Component
{
    /** The shipment whose step is being recorded (0 = none). */
    #[Locked]
    public int $acting = 0;

    #[Locked]
    public string $action = '';

    #[Locked]
    public string $entryKey = '';

    public string $receivedBy = '';

    public string $remarks = '';

    public string $latitude = '';

    public string $longitude = '';

    public string $accuracy = '';

    public function mount(): void
    {
        abort_unless(Auth::user()->can('shipment.deliver'), 403);
    }

    public function startStep(int $shipmentId, string $action): void
    {
        $shipment = $this->mine()->whereKey($shipmentId)->firstOrFail();
        Gate::authorize('track', $shipment);

        if (! in_array($action, ShipmentService::DRIVER_STEPS, true)) {
            return;
        }

        $this->acting = $shipment->id;
        $this->action = $action;
        $this->entryKey = (string) Str::uuid();
        $this->receivedBy = $action === 'delivered' ? (string) $shipment->contact_name : '';
        $this->remarks = '';
        $this->latitude = $this->longitude = $this->accuracy = '';
        $this->resetErrorBag();
    }

    public function dismiss(): void
    {
        $this->acting = 0;
        $this->action = '';
        $this->resetErrorBag();
    }

    public function saveStep(ShipmentService $service): void
    {
        if ($this->acting === 0) {
            return;
        }

        $shipment = $this->mine()->whereKey($this->acting)->firstOrFail();
        Gate::authorize('track', $shipment);
        $this->resetErrorBag();

        try {
            $service->track($shipment, [
                'status' => $this->action, 'remarks' => $this->remarks, 'received_by' => $this->receivedBy, 'entry_key' => $this->entryKey,
                'latitude' => $this->latitude, 'longitude' => $this->longitude, 'accuracy_m' => $this->accuracy === '' ? '' : (string) (int) round((float) $this->accuracy),
            ], Auth::user(), 'app');
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('workflow', $e->getMessage());

            return;
        }

        session()->flash('status', $shipment->shipment_number.': '.(Shipment::STATUSES[$this->action] ?? $this->action).'.');
        $this->redirectRoute('delivery.mine', navigate: false);
    }

    /** @return Builder<Shipment> */
    private function mine()
    {
        return Shipment::query()->where('driver_user_id', Auth::id());
    }

    public function render(): View
    {
        return view('delivery.my-deliveries', [
            'open' => $this->mine()->whereIn('status', Shipment::ON_THE_WAY)->orderBy('promised_by')->orderBy('id')->get(),
            'done' => $this->mine()->whereIn('status', Shipment::FINISHED)->where('status_at', '>=', now()->subDays(2))->orderByDesc('status_at')->limit(10)->get(),
            'today' => now(),
        ]);
    }
}
