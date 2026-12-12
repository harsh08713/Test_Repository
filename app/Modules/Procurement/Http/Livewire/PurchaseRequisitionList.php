<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Shared\Enums\ApprovalStatus;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Purchase requisitions of the branches the person works in. "To order" is the buyer's queue (PurchaseRequisition::scopeToOrder). */
#[Title('Purchase requisitions')]
class PurchaseRequisitionList extends Component
{
    use WithPagination;

    public const PER_PAGE = 20;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $status = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', PurchaseRequisition::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'status', 'branch'], true)) {
            $this->resetPage();
        }
    }

    public function render(): View
    {
        $term = trim($this->search);
        $like = '%'.addcslashes($term, '%_\\').'%';

        $requisitions = PurchaseRequisition::query()->with(['location:id,name', 'department:id,name', 'requester:id,name'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('requisition_number', 'like', $like)->orWhere('purpose', 'like', $like)))
            ->when(ApprovalStatus::tryFrom($this->status) !== null, fn (Builder $q) => $q->where('approval_status', $this->status))
            ->when($this->status === 'to_order', fn (Builder $q) => $q->toOrder())
            ->when(in_array($this->status, ['closed', 'cancelled'], true), fn (Builder $q) => $q->where('state', $this->status))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('location_id', (int) $this->branch))
            ->orderByDesc('id')->paginate(self::PER_PAGE);

        return view('procurement.requisition-list', [
            'requisitions' => $requisitions,
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
            'canCreate' => Gate::allows('create', PurchaseRequisition::class),
        ]);
    }
}
