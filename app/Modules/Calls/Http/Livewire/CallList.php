<?php

namespace App\Modules\Calls\Http\Livewire;

use App\Models\User;
use App\Modules\Calls\Http\Livewire\Concerns\LogsCalls;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallAccess;
use App\Modules\Calls\Services\CallSettings;
use App\Modules\Calls\Support\PhoneNumber;
use App\Modules\CRM\Services\LeadAccess;
use App\Modules\CRM\Services\SalesTeamService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** The calls a person may see (their own, their teams', or everyone's — CallAccess), newest first; the call-back list is the same rule as My calls and the Today board. */
#[Title('Calls')]
class CallList extends Component
{
    use LogsCalls, WithPagination;

    public const PER_PAGE = 25;

    public const SHOW = ['all' => 'Every call', 'to_return' => 'Missed, to call back'];

    #[Url(as: 'show')]
    public string $show = 'all';

    #[Url(as: 'person')]
    public string $person = '';

    #[Url(as: 'direction')]
    public string $direction = '';

    #[Url(as: 'outcome')]
    public string $outcome = '';

    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'to')]
    public string $to = '';

    #[Url(as: 'q')]
    public string $search = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', PhoneCall::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['show', 'person', 'direction', 'outcome', 'from', 'to', 'search'], true)) {
            $this->resetPage();
        }
    }

    protected function afterCallSaved(PhoneCall $call): void
    {
        $this->resetPage();
    }

    public function render(CallAccess $access, LeadAccess $leads, CallSettings $settings, SalesTeamService $teams): View
    {
        $me = Auth::user();
        abort_unless($me instanceof User, 403);

        $people = $this->people($access, $me, $teams);
        $date = fn (string $v): ?CarbonImmutable => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $v) ?: null : null;
        $from = $date($this->from);
        $to = $date($this->to);
        $number = PhoneNumber::normalise($this->search);
        $digits = preg_replace('/\D/', '', $this->search) ?? '';

        $calls = $access->restrict(PhoneCall::query(), $me)->with(['user:id,name', 'lead', 'review:id,phone_call_id,score'])
            ->when($this->show === 'to_return', fn (Builder $q) => $q->toReturn(now(), $settings->windowDays()))
            ->when(ctype_digit($this->person) && array_key_exists((int) $this->person, $people), fn (Builder $q) => $q->where('phone_calls.user_id', (int) $this->person))
            ->when(array_key_exists($this->direction, PhoneCall::DIRECTIONS), fn (Builder $q) => $q->where('phone_calls.direction', $this->direction))
            ->when(array_key_exists($this->outcome, PhoneCall::OUTCOMES), fn (Builder $q) => $q->where('phone_calls.outcome', $this->outcome))
            ->when($from !== null, fn (Builder $q) => $q->where('phone_calls.started_at', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('phone_calls.started_at', '<', $to?->addDay()))
            ->when($number !== null, fn (Builder $q) => $q->where('phone_calls.phone', $number))
            ->when($number === null && strlen($digits) >= 4, fn (Builder $q) => $q->where('phone_calls.phone', 'like', '%'.$digits.'%'))
            ->orderByDesc('phone_calls.started_at')->orderByDesc('phone_calls.id')
            ->paginate(self::PER_PAGE);

        return view('calls.list', [
            'calls' => $calls,
            'openable' => $leads->openable($me, $calls->getCollection()->pluck('lead')->filter()->all()),
            'people' => $people,
            'shows' => self::SHOW,
            'canLog' => Gate::allows('create', PhoneCall::class),
        ]);
    }

    /** @return array<int, string> the people whose calls this person may see */
    private function people(CallAccess $access, User $me, SalesTeamService $teams): array
    {
        $staff = $teams->staff();
        $visible = $access->people($me);

        return $visible === null ? $staff : array_intersect_key($staff, array_flip($visible));
    }
}
