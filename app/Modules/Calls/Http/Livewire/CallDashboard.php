<?php

namespace App\Modules\Calls\Http\Livewire;

use App\Models\User;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallAccess;
use App\Modules\Calls\Services\CallFigures;
use App\Modules\Calls\Services\CallSettings;
use App\Modules\CRM\Services\FollowupAgenda;
use App\Modules\CRM\Services\SalesTeamService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The call dashboard: how many calls, how many got through, the talk time, what was missed and is still to call back, each person's day (talk time,
 * calls, time between calls), the busy hours and how the reviewed calls scored. Over the calls the viewer may see (CallAccess); every figure from CallFigures.
 */
#[Title('Call dashboard')]
class CallDashboard extends Component
{
    public const PERIODS = ['today' => 'Today', 'yesterday' => 'Yesterday', 'this_week' => 'This week', 'this_month' => 'This month', 'last_30' => 'Last 30 days'];

    #[Url(as: 'period')]
    public string $period = 'today';

    #[Url(as: 'team')]
    public string $team = '';

    #[Url(as: 'person')]
    public string $person = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', PhoneCall::class);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string} */
    public static function window(string $period, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $period = array_key_exists($period, self::PERIODS) ? $period : 'today';

        [$from, $to] = match ($period) {
            'yesterday' => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
            'this_week' => [$now->startOfWeek(), $now->endOfDay()],
            'this_month' => [$now->startOfMonth(), $now->endOfDay()],
            'last_30' => [$now->subDays(29)->startOfDay(), $now->endOfDay()],
            default => [$now->startOfDay(), $now->endOfDay()],
        };

        return [$from, $to, self::PERIODS[$period]];
    }

    public function render(CallFigures $figures, CallAccess $access, CallSettings $settings, FollowupAgenda $agenda, SalesTeamService $teams): View
    {
        Gate::authorize('viewAny', PhoneCall::class);
        $me = Auth::user();
        abort_unless($me instanceof User, 403);

        [$from, $to, $label] = self::window($this->period);

        $staff = $teams->staff();
        $visible = $access->people($me);
        $people = $visible === null ? $staff : array_intersect_key($staff, array_flip($visible));
        $teamOptions = $agenda->teams($me);

        $chosen = null;

        if (ctype_digit($this->team) && array_key_exists((int) $this->team, $teamOptions)) {
            $chosen = $agenda->teamUserIds($me, (int) $this->team);
        }

        if (ctype_digit($this->person) && array_key_exists((int) $this->person, $people)) {
            $chosen = $chosen === null ? [(int) $this->person] : array_values(array_intersect($chosen, [(int) $this->person]));
        }

        $calls = $figures->calls($me, $from, $to, $chosen);
        $now = now();
        $toCallBack = $access->restrict(PhoneCall::query(), $me)->toReturn($now, $settings->windowDays())
            ->when($chosen !== null, fn ($q) => $q->whereIn('phone_calls.user_id', $chosen))->count();

        return view('calls.dashboard', [
            'label' => $label,
            'periods' => self::PERIODS,
            'teamOptions' => $teamOptions,
            'people' => $people,
            'totals' => $figures->totals($calls),
            'toCallBack' => $toCallBack,
            'rows' => $figures->byPerson($calls, $me, $settings->windowDays(), $now),
            'hours' => $figures->byHour($calls),
            'quality' => $figures->quality($calls),
            'windowDays' => $settings->windowDays(),
        ]);
    }
}
