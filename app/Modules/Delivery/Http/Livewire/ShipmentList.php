<?php

namespace App\Modules\Delivery\Http\Livewire;

use App\Modules\Delivery\Models\Carrier;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Services\ShipmentAccess;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Shipments the person may see (ShipmentAccess), newest first. "Late" is Shipment::scopeLate — the same rule as the Today tile. */
#[Title('Deliveries')]
class ShipmentList extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $status = '';

    #[Url(as: 'carrier')]
    public string $carrier = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Shipment::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'status', 'carrier', 'branch'], true)) {
            $this->resetPage();
        }
    }

    public function render(ShipmentAccess $access): View
    {
        $term = trim($this->search);
        $like = '%'.addcslashes($term, '%_\\').'%';

        $shipments = $access->restrict(Shipment::query(), Auth::user())
            ->with(['carrier:id,name,kind,tracking_url', 'location:id,name', 'invoice:id,invoice_number'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('shipments.shipment_number', 'like', $like)->orWhere('shipments.tracking_number', 'like', $like)
                ->orWhere('shipments.customer_name', 'like', $like)->orWhere('shipments.city', 'like', $like)->orWhere('shipments.pin_code', 'like', $like)
                ->orWhereIn('shipments.sales_invoice_id', fn ($s) => $s->from('sales_invoices')->select('id')->where('invoice_number', 'like', $like))))
            ->when(array_key_exists($this->status, Shipment::STATUSES), fn (Builder $q) => $q->where('shipments.status', $this->status))
            ->when($this->status === 'late', fn (Builder $q) => $q->late(now()))
            ->when($this->status === 'on_the_way', fn (Builder $q) => $q->whereIn('shipments.status', Shipment::ON_THE_WAY))
            ->when(ctype_digit($this->carrier), fn (Builder $q) => $q->where('shipments.carrier_id', (int) $this->carrier))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('shipments.location_id', (int) $this->branch))
            ->orderByDesc('shipments.id')->paginate(self::PER_PAGE);

        return view('delivery.shipment-list', [
            'shipments' => $shipments,
            'statuses' => Shipment::STATUSES,
            'carriers' => Carrier::query()->orderBy('name')->pluck('name', 'id')->all(),
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
            'canCreate' => Auth::user()->can('shipment.create'),
            'today' => now(),
        ]);
    }
}
