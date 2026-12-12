<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Shared\Enums\ApprovalStatus;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Purchase returns and debit notes at the branches the person works in, the newest first. */
#[Title('Purchase returns')]
class PurchaseReturnList extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $status = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', PurchaseReturn::class);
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

        $returns = PurchaseReturn::query()->with(['location:id,name', 'grn:id,grn_number'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('return_number', 'like', $like)->orWhere('supplier_name', 'like', $like)))
            ->when(ApprovalStatus::tryFrom($this->status) !== null, fn (Builder $q) => $q->where('approval_status', $this->status))
            ->when($this->status === 'unposted', fn (Builder $q) => $q->where('approval_status', 'approved')->whereNull('posted_at'))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('location_id', (int) $this->branch))
            ->orderByDesc('return_date')->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return view('procurement.return-list', [
            'returns' => $returns,
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }
}
