<?php

namespace App\Modules\Calls\Services;

use App\Models\User;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Notifications\MissedCallNotification;
use App\Modules\Calls\Support\PhoneNumber;
use App\Modules\CRM\Models\Lead;
use App\Modules\CRM\Models\SalesTeam;
use App\Modules\CRM\Models\SalesTeamMember;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Support\Format;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The missed-call sweep (`calls:missed`, every five minutes): it stamps a missed call as returned once a later call with the number got through, tells
 * the person whose phone it rang on (`calls.missed_alert`), and tells their team's manager when nobody has got through after
 * `calls.missed_escalate_minutes` (0 = never). Each notice is **claimed** by a conditional UPDATE of its stamp before it is sent, so overlapping runs
 * tell nobody twice; a notice that fails is logged and never undoes the claim (the call-back list still shows the call).
 *
 * What is still to call back is PhoneCall::scopeToReturn — worked out when asked, so the list is right before the sweep has run.
 */
final class CallSweep
{
    private const BATCH = 1000;

    /** The longest window a company may set (calls.missed_window_days). */
    private const MAX_WINDOW = 30;

    public function __construct(private readonly SettingsService $settings) {}

    /** @return array{returned: int, alerted: int, escalated: int} */
    public function run(?CarbonInterface $now = null): array
    {
        $now ??= now();

        return ['returned' => $this->settle($now), 'alerted' => $this->alert($now), 'escalated' => $this->escalate($now)];
    }

    /** Stamp missed calls that a later connected call with the number has answered: the history the reports read. */
    public function settle(CarbonInterface $now): int
    {
        $count = 0;
        $candidates = PhoneCall::withoutGlobalScopes(Tenancy::SCOPES)->where('direction', 'incoming')->whereIn('outcome', PhoneCall::MISSED)
            ->whereNull('returned_at')->where('started_at', '>=', $now->copy()->subDays(self::MAX_WINDOW + 1))
            ->orderBy('id')->limit(self::BATCH)->get(['id', 'company_id', 'phone', 'started_at']);

        foreach ($candidates as $call) {
            $back = PhoneCall::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $call->company_id)->where('phone', $call->phone)
                ->where('started_at', '>', $call->started_at)->where('outcome', 'connected')->orderBy('started_at')->orderBy('id')->first(['id', 'started_at']);

            if ($back === null) {
                continue;
            }

            $count += PhoneCall::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($call->getKey())->whereNull('returned_at')
                ->update(['returned_at' => $back->started_at, 'returned_by_call_id' => $back->getKey(), 'updated_at' => $now]);
        }

        return $count;
    }

    public function alert(CarbonInterface $now): int
    {
        $sent = 0;

        foreach ($this->toReturn($now)->whereNull('alerted_at')->get() as $call) {
            if (! $this->setting('calls.missed_alert', (int) $call->company_id) || ! $this->claim($call, 'alerted_at', $now)) {
                continue;
            }

            $person = User::query()->where('is_active', true)->find($call->user_id);

            if ($person !== null) {
                $sent += $this->tell($person, $call, null);
            }
        }

        return $sent;
    }

    public function escalate(CarbonInterface $now): int
    {
        $sent = 0;

        foreach ($this->toReturn($now)->whereNull('escalated_at')->get() as $call) {
            $minutes = (int) $this->setting('calls.missed_escalate_minutes', (int) $call->company_id);

            if ($minutes <= 0 || $call->started_at->gt($now->copy()->subMinutes($minutes)) || ! $this->claim($call, 'escalated_at', $now)) {
                continue;
            }

            $person = User::query()->find($call->user_id);
            $manager = $this->managerOf((int) $call->user_id, (int) $call->company_id, $now);

            if ($person !== null && $manager !== null) {
                $sent += $this->tell($manager, $call, $person->name);
            }
        }

        return $sent;
    }

    /** @return Builder<PhoneCall> missed calls still to call back, in every company, each within its own company's window */
    private function toReturn(CarbonInterface $now): Builder
    {
        return PhoneCall::withoutGlobalScopes(Tenancy::SCOPES)->toReturn($now, self::MAX_WINDOW)->orderBy('started_at')->limit(self::BATCH)
            ->select(['phone_calls.id', 'phone_calls.company_id', 'phone_calls.user_id', 'phone_calls.phone', 'phone_calls.started_at', 'phone_calls.lead_id'])
            ->where(function ($q) use ($now) {
                // each company's own window; the query above took the widest
                foreach ($this->windows() as $companyId => $days) {
                    $q->orWhere(fn ($w) => $w->where('phone_calls.company_id', $companyId)->where('phone_calls.started_at', '>=', $now->copy()->subDays($days)));
                }
            });
    }

    /** @return array<int, int> company id => days a missed call stays on the call-back list */
    private function windows(): array
    {
        $ids = PhoneCall::withoutGlobalScopes(Tenancy::SCOPES)->distinct()->pluck('company_id');
        $out = [];

        foreach ($ids as $id) {
            $out[(int) $id] = max(1, min(self::MAX_WINDOW, (int) $this->setting('calls.missed_window_days', (int) $id)));
        }

        return $out === [] ? [0 => 1] : $out;
    }

    private function setting(string $key, int $companyId): mixed
    {
        return $this->settings->get($key, $companyId);
    }

    /** Stamp $column on a call still unstamped: true for the one run that got there first. */
    private function claim(PhoneCall $call, string $column, CarbonInterface $now): bool
    {
        return PhoneCall::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($call->getKey())->whereNull($column)->update([$column => $now, 'updated_at' => $now]) === 1;
    }

    private function tell(User $to, PhoneCall $call, ?string $person): int
    {
        $lead = $call->lead_id === null ? null : Lead::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $call->company_id)->find($call->lead_id, ['id', 'lead_number', 'name']);
        $from = $lead === null ? PhoneNumber::display($call->phone) : "{$lead->name} ({$lead->lead_number})";

        try {
            $to->notify(new MissedCallNotification($from, Format::dateTime($call->started_at), route('calls.index', ['show' => 'to_return'], false), $person));

            return 1;
        } catch (Throwable $e) {
            Log::warning('A missed-call notice could not be sent.', ['call' => $call->getKey(), 'error' => $e->getMessage()]);

            return 0;
        }
    }

    /** The active manager of the active team the person is on today — never the person themselves. */
    private function managerOf(int $userId, int $companyId, CarbonInterface $now): ?User
    {
        $teamId = SalesTeamMember::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->where('user_id', $userId)
            ->where('joined_on', '<=', $now->toDateString())
            ->where(fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>=', $now->toDateString()))
            ->value('sales_team_id');

        $managerId = $teamId === null ? null : SalesTeam::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->where('status', 'active')
            ->whereKey($teamId)->value('manager_user_id');

        if ($managerId === null || (int) $managerId === $userId) {
            return null;
        }

        return User::query()->where('is_active', true)->find($managerId);
    }
}
