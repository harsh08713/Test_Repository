<?php

namespace App\Modules\InstalledBase\Http\Livewire;

use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Upgrade offers of the branches the person works in. "To collect" is the Today tile's list (UpgradeOffer::scopeToCollect). */
#[Title('Upgrade offers')]
class OfferList extends Component
{
    use WithPagination;

    public const PER_PAGE = 20;

    #[Url(as: 'q')]
    public string $search = '';

    /** live | to_collect | a stage | '' (all) */
    #[Url(as: 'show')]
    public string $show = 'live';

    #[Url(as: 'branch')]
    public string $branch = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', UpgradeOffer::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'show', 'branch'], true)) {
            $this->resetPage();
        }
    }

    public function render(): View
    {
        $term = trim($this->search);
        $like = '%'.addcslashes($term, '%_\\').'%';

        $offers = UpgradeOffer::query()->with(['location:id,name', 'owner:id,name'])->withCount('buybacks')
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('offer_number', 'like', $like)->orWhere('customer_name', 'like', $like)))
            ->when($this->show === 'live', fn (Builder $q) => $q->whereIn('stage', ['open', 'sent']))
            ->when($this->show === 'to_collect', fn (Builder $q) => $q->toCollect())
            ->when(array_key_exists($this->show, UpgradeOffer::STAGES), fn (Builder $q) => $q->where('stage', $this->show))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('location_id', (int) $this->branch))
            ->orderByDesc('offer_date')->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return view('installed-base.offer-list', [
            'offers' => $offers,
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
            'canCreate' => Gate::allows('create', UpgradeOffer::class),
        ]);
    }
}
