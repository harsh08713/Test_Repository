<?php

namespace App\Modules\Tenders\Http\Livewire;

use App\Modules\Shared\Models\Location;
use App\Modules\Tenders\Enums\TenderStage;
use App\Modules\Tenders\Models\Tender;
use App\Modules\Tenders\Services\TenderFigures;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** The tenders of the branches the person works in, with the desk's figures. "Due soon" is the Today tile's list (Tender::scopeDueSoon); "EMD with buyers" the money to get back. */
#[Title('Tenders')]
class TenderList extends Component
{
    use WithPagination;

    public const PER_PAGE = 20;

    #[Url(as: 'q')]
    public string $search = '';

    /** '' | open | due_soon | emd_out | emd_claim | a stage */
    #[Url(as: 'show')]
    public string $show = 'open';

    #[Url(as: 'branch')]
    public string $branch = '';

    /** '' | government | private */
    #[Url(as: 'sector')]
    public string $sector = '';

    #[Url(as: 'portal')]
    public string $portal = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Tender::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'show', 'branch', 'sector', 'portal'], true)) {
            $this->resetPage();
        }
    }

    public function render(TenderFigures $figures): View
    {
        $term = trim($this->search);
        $like = '%'.addcslashes($term, '%_\\').'%';
        $stage = TenderStage::tryFrom($this->show);

        $tenders = Tender::query()->with(['location:id,name', 'owner:id,name'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('tender_number', 'like', $like)->orWhere('reference_no', 'like', $like)
                ->orWhere('buyer_name', 'like', $like)->orWhere('title', 'like', $like)->orWhere('buyer_city', 'like', $like)))
            ->when($this->show === 'open', fn (Builder $q) => $q->whereIn('stage', TenderStage::open()))
            ->when($this->show === 'due_soon', fn (Builder $q) => $q->dueSoon(now()))
            ->when($this->show === 'emd_out', fn (Builder $q) => $q->emdOutstanding())
            ->when($this->show === 'emd_claim', fn (Builder $q) => $q->emdToClaim())
            ->when($stage !== null, fn (Builder $q) => $q->where('stage', $stage->value))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('location_id', (int) $this->branch))
            ->when($this->sector === 'government', fn (Builder $q) => $q->whereIn('buyer_type', Tender::GOVERNMENT))
            ->when($this->sector === 'private', fn (Builder $q) => $q->whereNotIn('buyer_type', Tender::GOVERNMENT))
            ->when(array_key_exists($this->portal, Tender::PORTALS), fn (Builder $q) => $q->where('portal', $this->portal))
            ->when(in_array($this->show, ['open', 'due_soon'], true), fn (Builder $q) => $q->orderBy('due_at'), fn (Builder $q) => $q->orderByDesc('due_at'))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return view('tenders.tender-list', [
            'tenders' => $tenders,
            'figures' => $figures->summary(now()),
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
            'stages' => TenderStage::cases(),
            'canCreate' => Gate::allows('create', Tender::class),
        ]);
    }
}
