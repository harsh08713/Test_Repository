<?php

namespace App\Modules\JobWork\Http\Livewire;

use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\JobWork\Services\JobWorkFigures;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Job work orders at the branches the person works in, with what is still with each job worker and when it is due back. */
#[Title('Job work')]
class JobWorkList extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'state')]
    public string $state = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', JobWorkOrder::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'state', 'branch'], true)) {
            $this->resetPage();
        }
    }

    public function render(JobWorkFigures $figures): View
    {
        $like = '%'.addcslashes(trim($this->search), '%_\\').'%';

        $orders = JobWorkOrder::query()->with('location:id,name')
            ->when(trim($this->search) !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('order_number', 'like', $like)->orWhere('supplier_name', 'like', $like)
                ->orWhere('process', 'like', $like)->orWhere('output_item_name', 'like', $like)))
            ->when(array_key_exists($this->state, JobWorkOrder::STATES), fn (Builder $q) => $q->where('state', $this->state))
            ->when($this->state === 'late', fn (Builder $q) => $q->late(now()))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('location_id', (int) $this->branch))
            ->orderByDesc('order_date')->orderByDesc('id')->paginate(self::PER_PAGE);

        return view('job-work.list', [
            'orders' => $orders,
            'figures' => $orders->getCollection()->mapWithKeys(fn (JobWorkOrder $o): array => [$o->id => $figures->forOrder($o)])->all(),
            'states' => JobWorkOrder::STATES,
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
            'canCreate' => Gate::allows('create', JobWorkOrder::class),
        ]);
    }
}
