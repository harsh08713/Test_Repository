<?php

namespace App\Modules\Accounting\Http\Livewire;

use App\Models\User;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Services\Outstanding;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use stdClass;

/**
 * What customers owe us and what we owe suppliers (A2): one row per party with its open bills aged into buckets, money of theirs not yet set against a bill, and
 * the net — as on a day, at the branches the person works in. Payables need `books.view` as well. Figures only from `Outstanding`.
 */
#[Title('Outstanding')]
class OutstandingList extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    #[Url(as: 'side')]
    public string $side = Bill::RECEIVABLE;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    #[Url(as: 'person')]
    public string $person = '';

    #[Url(as: 'city')]
    public string $city = '';

    #[Url(as: 'on')]
    public string $asOn = '';

    #[Url(as: 'overdue')]
    public bool $overdueOnly = false;

    public function mount(): void
    {
        Gate::authorize('outstanding.list');

        if (! in_array($this->side, [Bill::RECEIVABLE, Bill::PAYABLE], true) || ! Gate::allows('outstanding.side', $this->side)) {
            $this->side = Bill::RECEIVABLE;
        }
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['side', 'search', 'branch', 'person', 'city', 'asOn', 'overdueOnly'], true)) {
            $this->resetPage();
        }
    }

    public function updatedSide(): void
    {
        if (! in_array($this->side, [Bill::RECEIVABLE, Bill::PAYABLE], true) || ! Gate::allows('outstanding.side', $this->side)) {
            $this->side = Bill::RECEIVABLE;
        }

        $this->person = '';
    }

    public function render(Outstanding $figures, TenantContext $tenant): View
    {
        Gate::authorize('outstanding.list');
        /** @var User $user */
        $user = Auth::user();
        $companyId = (int) $tenant->activeCompanyId();
        $reach = $tenant->accessibleLocationIdsFor($user, $companyId);
        $side = Gate::allows('outstanding.side', $this->side) ? $this->side : Bill::RECEIVABLE;
        $asOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->asOn) === 1 && strtotime($this->asOn) !== false && $this->asOn <= now()->toDateString() ? $this->asOn : now()->toDateString();
        $branches = Location::query()->orderBy('name')->pluck('name', 'id')->all();
        $people = $side === Bill::RECEIVABLE ? $this->salespeople($companyId, $reach) : [];

        $filters = array_filter([
            'search' => trim($this->search) !== '' ? mb_substr(trim($this->search), 0, 100) : null,
            'location_id' => ctype_digit($this->branch) && isset($branches[(int) $this->branch]) ? (int) $this->branch : null,
            'salesperson_id' => ctype_digit($this->person) && isset($people[(int) $this->person]) ? (int) $this->person : null,
            'overdue' => $this->overdueOnly ?: null,
        ], fn ($v) => $v !== null);

        $rows = $figures->parties($companyId, $side, $asOn, $reach, $filters);
        $cities = $rows->pluck('city')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        if ($this->city !== '' && in_array($this->city, $cities, true)) {
            $rows = $rows->filter(fn (stdClass $r) => $r->city === $this->city)->values();
        }

        $sum = fn (string $key) => $rows->reduce(fn (string $c, stdClass $r) => bcadd($c, (string) $r->{$key}, 2), '0.00');
        $totals = ['outstanding' => $sum('outstanding'), 'overdue' => $sum('overdue'), 'on_account' => $sum('on_account'), 'net' => $sum('net')];

        foreach (array_keys(Outstanding::BUCKETS) as $bucket) {
            $totals[$bucket] = $sum($bucket);
        }

        $page = max(1, $this->getPage());
        $paged = new LengthAwarePaginator($rows->forPage($page, self::PER_PAGE)->values(), $rows->count(), self::PER_PAGE, $page, ['path' => route('accounts.outstanding.index'), 'pageName' => 'page']);

        return view('accounts.outstanding-list', [
            'parties' => $paged,
            'totals' => $totals,
            'onDate' => $asOn,
            'sideNow' => $side,
            'branches' => $branches,
            'people' => $people,
            'cities' => $cities,
            'buckets' => Outstanding::BUCKETS,
            'seesPayables' => Gate::allows('outstanding.side', Bill::PAYABLE),
        ]);
    }

    /**
     * Salespeople with a customer bill at the person's branches.
     *
     * @param  list<int>|null  $reach
     * @return array<int, string>
     */
    private function salespeople(int $companyId, ?array $reach): array
    {
        return DB::table('bills')->join('users', 'users.id', '=', 'bills.salesperson_id')
            ->where('bills.company_id', $companyId)->where('bills.side', Bill::RECEIVABLE)->whereNull('bills.cancelled_at')
            ->when($reach !== null, fn ($q) => $q->whereIn('bills.location_id', $reach === [] ? [0] : $reach))
            ->distinct()->orderBy('users.name')->pluck('users.name', 'users.id')->all();
    }
}
