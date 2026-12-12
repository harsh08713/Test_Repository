<?php

namespace App\Modules\InstalledBase\Http\Livewire;

use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The machines at customers' sites of the branches the person works in. "Cover ending" is the Today tile's list (InstalledMachine::scopeCoverEnding); "Old
 * machines" those installed at least five years ago — the old clients to approach for a new machine.
 */
#[Title('Installed base')]
class MachineList extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    public const OLD_YEARS = 5;

    #[Url(as: 'q')]
    public string $search = '';

    /** in_service | cover_ending | old | left | '' (all) */
    #[Url(as: 'show')]
    public string $show = 'in_service';

    #[Url(as: 'branch')]
    public string $branch = '';

    #[Url(as: 'customer')]
    public string $customer = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', InstalledMachine::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'show', 'branch', 'customer'], true)) {
            $this->resetPage();
        }
    }

    public function render(SettingsService $settings): View
    {
        $term = trim($this->search);
        $like = '%'.addcslashes($term, '%_\\').'%';
        $days = (int) $settings->get('installed_base.cover_notice_days');

        $machines = InstalledMachine::query()->with(['customer:id,name', 'location:id,name'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('description', 'like', $like)->orWhere('serial_no', 'like', $like)
                ->orWhere('make', 'like', $like)->orWhere('model', 'like', $like)->orWhere('department', 'like', $like)
                ->orWhereIn('customer_ledger_id', fn ($s) => $s->select('id')->from('ledgers')->where('name', 'like', $like))))
            ->when($this->show === 'in_service', fn (Builder $q) => $q->whereIn('state', InstalledMachine::IN_SERVICE))
            ->when($this->show === 'cover_ending', fn (Builder $q) => $q->coverEnding(now(), $days))
            ->when($this->show === 'old', fn (Builder $q) => $q->olderThan(now(), self::OLD_YEARS))
            ->when($this->show === 'left', fn (Builder $q) => $q->whereNotIn('state', InstalledMachine::IN_SERVICE))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('location_id', (int) $this->branch))
            ->when(ctype_digit($this->customer), fn (Builder $q) => $q->where('customer_ledger_id', (int) $this->customer))
            ->orderBy('installed_on')->orderBy('id')
            ->paginate(self::PER_PAGE);

        return view('installed-base.machine-list', [
            'machines' => $machines,
            'counts' => [
                'in_service' => InstalledMachine::query()->whereIn('state', InstalledMachine::IN_SERVICE)->count(),
                'cover_ending' => InstalledMachine::query()->coverEnding(now(), $days)->count(),
                'old' => InstalledMachine::query()->olderThan(now(), self::OLD_YEARS)->count(),
            ],
            'days' => $days,
            'years' => self::OLD_YEARS,
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
            'canCreate' => Gate::allows('create', InstalledMachine::class),
            'canOffer' => Gate::allows('create', UpgradeOffer::class),
        ]);
    }
}
