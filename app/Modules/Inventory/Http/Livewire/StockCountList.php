<?php

namespace App\Modules\Inventory\Http\Livewire;

use App\Modules\Inventory\Models\StockCount;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Stock counts of the branches the person works in, newest first, with where each stands and how many lines it has and has counted. */
#[Title('Stock counts')]
class StockCountList extends Component
{
    use WithPagination;

    public const PER_PAGE = 20;

    /** @var array<string, string> */
    public const STANDING = ['counting' => 'Counting', 'review' => 'Review', 'pending' => 'Waiting for approval', 'posted' => 'Posted', 'unposted' => 'Approved, not posted', 'cancelled' => 'Cancelled'];

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'standing')]
    public string $standing = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', StockCount::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'standing', 'branch'], true)) {
            $this->resetPage();
        }
    }

    public function render(): View
    {
        $like = '%'.addcslashes(trim($this->search), '%_\\').'%';
        $open = fn (Builder $q) => $q->where('state', 'open')->whereIn('approval_status', ['draft', 'rejected']);

        $counts = StockCount::query()
            ->when(trim($this->search) !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('count_number', 'like', $like)->orWhere('remarks', 'like', $like)))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('location_id', (int) $this->branch))
            ->when($this->standing === 'counting', fn (Builder $q) => $open($q)->where('stage', 'counting'))
            ->when($this->standing === 'review', fn (Builder $q) => $open($q)->where('stage', 'review'))
            ->when($this->standing === 'pending', fn (Builder $q) => $q->where('state', 'open')->where('approval_status', 'pending'))
            ->when($this->standing === 'posted', fn (Builder $q) => $q->whereNotNull('posted_at'))
            ->when($this->standing === 'unposted', fn (Builder $q) => $q->where('state', 'open')->where('approval_status', 'approved')->whereNull('posted_at'))
            ->when($this->standing === 'cancelled', fn (Builder $q) => $q->where('state', 'cancelled'))
            ->with(['location:id,name'])->orderByDesc('id')->paginate(self::PER_PAGE);

        $tallies = DB::table('stock_count_lines')->whereIn('stock_count_id', $counts->pluck('id'))->groupBy('stock_count_id')
            ->selectRaw('stock_count_id, count(*) as lines_total, sum(counted_quantity is not null) as counted, sum(counted_quantity is not null and counted_quantity <> book_quantity) as differing')
            ->get()->keyBy('stock_count_id');

        return view('inventory.counts.list', [
            'counts' => $counts,
            'tallies' => $tallies,
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
            'canCreate' => Gate::allows('create', StockCount::class),
        ]);
    }
}
