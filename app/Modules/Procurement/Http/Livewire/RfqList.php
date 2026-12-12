<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Modules\Procurement\Models\Rfq;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Requests for quotation of the branches the person works in. "To decide" is the buyer's queue (Rfq::scopeToDecide), the same rule as the Today tile. */
#[Title('Supplier quotations')]
class RfqList extends Component
{
    use WithPagination;

    public const PER_PAGE = 20;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'state')]
    public string $state = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Rfq::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'state', 'branch'], true)) {
            $this->resetPage();
        }
    }

    public function render(): View
    {
        $term = trim($this->search);
        $like = '%'.addcslashes($term, '%_\\').'%';

        $rfqs = Rfq::query()->with(['location:id,name'])
            ->withCount(['items', 'suppliers', 'suppliers as quoted_count' => fn (Builder $q) => $q->where('state', 'quoted')])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('rfq_number', 'like', $like)
                ->orWhereExists(fn ($e) => $e->from('rfq_items as i')->whereColumn('i.rfq_id', 'rfqs.id')->whereNull('i.deleted_at')->where('i.item_name', 'like', $like))
                ->orWhereExists(fn ($e) => $e->from('rfq_suppliers as s')->whereColumn('s.rfq_id', 'rfqs.id')->whereNull('s.deleted_at')->where('s.supplier_name', 'like', $like))))
            ->when(array_key_exists($this->state, Rfq::STATES), fn (Builder $q) => $q->where('state', $this->state))
            ->when($this->state === 'to_decide', fn (Builder $q) => $q->toDecide(now()))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('location_id', (int) $this->branch))
            ->orderByDesc('id')->paginate(self::PER_PAGE);

        return view('procurement.rfq-list', [
            'rfqs' => $rfqs,
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
            'states' => Rfq::STATES,
            'canCreate' => Gate::allows('create', Rfq::class),
        ]);
    }
}
