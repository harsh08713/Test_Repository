<?php

namespace App\Modules\Shared\Services;

use App\Models\User;
use App\Modules\Shared\Models\ActivityLog;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Who is using the system: for each person in the company, when they last signed in, how many changes they made in the period (from the audit log) and what they mostly work on, and which accounts have
 * gone quiet or never signed in. It is read from the audit log and the sign-in time and writes nothing; a change is anything the audit log recorded (created, updated, approved, …), so a person who only
 * looks at screens shows as "signed in, no changes". Only people who belong to the active company are listed, and only that company's audit entries are counted (the audit model's own scope).
 */
final class UserActivity
{
    /** The periods that can be asked for, in days. */
    public const PERIODS = [7, 30, 90];

    /** Signed in this long ago or more and nothing since: dormant. */
    public const DORMANT_DAYS = 30;

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @return array{
     *     days: int, since: string,
     *     summary: array{members: int, active: int, signed_in: int, never: int, dormant: int, actions: int},
     *     people: list<array{id: int, name: string, email: string, switched_off: bool, last_login_at: string|null, days_since_login: int|null, actions: int, created: int, updated: int, other: int, last_action_at: string|null, busiest: string|null, status: string}>,
     *     areas: list<array{area: string, actions: int}>,
     *     daily: list<array{date: string, actions: int}>
     * }
     */
    public function forPeriod(int $days = 30, ?CarbonInterface $now = null): array
    {
        $days = in_array($days, self::PERIODS, true) ? $days : 30;
        $now = ($now ?? now())->copy();
        $since = $now->copy()->subDays($days - 1)->startOfDay();
        $companyId = (int) $this->tenant->activeCompanyId();
        $morph = (new User)->getMorphClass();

        $members = User::query()->whereIn('id', DB::table('company_user')->where('company_id', $companyId)->select('user_id'))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'email', 'is_active', 'last_login_at']);

        $totals = [];

        foreach (ActivityLog::query()->where('causer_type', $morph)->where('created_at', '>=', $since)->groupBy('causer_id')
            ->selectRaw("causer_id, count(*) as total, sum(case when event = 'created' then 1 else 0 end) as created, sum(case when event = 'updated' then 1 else 0 end) as updated, max(created_at) as last_at")
            ->get() as $row) {
            $totals[(int) $row->getAttribute('causer_id')] = $row;
        }

        $busiest = [];

        foreach (ActivityLog::query()->where('causer_type', $morph)->where('created_at', '>=', $since)->whereNotNull('log_name')->groupBy('causer_id', 'log_name')
            ->selectRaw('causer_id, log_name, count(*) as total')->orderByDesc('total')->orderBy('log_name')->get() as $row) {
            $busiest[(int) $row->getAttribute('causer_id')] ??= (string) $row->getAttribute('log_name');   // the first of each person is their largest
        }

        $people = [];
        $summary = ['members' => 0, 'active' => 0, 'signed_in' => 0, 'never' => 0, 'dormant' => 0, 'actions' => 0];

        foreach ($members as $member) {
            $id = (int) $member->id;
            $row = $totals[$id] ?? null;
            $actions = $row === null ? 0 : (int) $row->getAttribute('total');
            $created = $row === null ? 0 : (int) $row->getAttribute('created');
            $updated = $row === null ? 0 : (int) $row->getAttribute('updated');
            $login = $member->last_login_at;
            $signedInRecently = $login !== null && $login->greaterThanOrEqualTo($since);

            $status = match (true) {
                ! $member->is_active => 'switched_off',
                $login === null => 'never',
                $actions > 0 => 'active',
                $signedInRecently => 'viewing',
                default => 'dormant',
            };

            if ($member->is_active) {
                $summary['members']++;
                $summary['actions'] += $actions;
                $summary['active'] += $actions > 0 ? 1 : 0;
                $summary['signed_in'] += $signedInRecently ? 1 : 0;
                $summary['never'] += $login === null ? 1 : 0;
                $summary['dormant'] += $status === 'dormant' ? 1 : 0;
            }

            $people[] = [
                'id' => $id, 'name' => (string) $member->name, 'email' => (string) $member->email, 'switched_off' => ! $member->is_active,
                'last_login_at' => $login?->toIso8601String(), 'days_since_login' => $login === null ? null : (int) $login->copy()->startOfDay()->diffInDays($now->copy()->startOfDay(), false),
                'actions' => $actions, 'created' => $created, 'updated' => $updated, 'other' => $actions - $created - $updated,
                'last_action_at' => $row === null ? null : Carbon::parse((string) $row->getAttribute('last_at'))->toIso8601String(), 'busiest' => $busiest[$id] ?? null, 'status' => $status,
            ];
        }

        // most active first; people with nothing last, in name order
        usort($people, fn (array $a, array $b): int => [-$a['actions'], $a['name'], $a['id']] <=> [-$b['actions'], $b['name'], $b['id']]);

        $areas = [];

        // only what people did (an entry the system wrote with nobody signed in is not a person's change), the same as the figures above
        foreach (ActivityLog::query()->where('causer_type', $morph)->where('created_at', '>=', $since)->whereNotNull('log_name')->groupBy('log_name')->selectRaw('log_name, count(*) as total')
            ->orderByDesc('total')->orderBy('log_name')->limit(10)->get() as $row) {
            $areas[] = ['area' => (string) $row->getAttribute('log_name'), 'actions' => (int) $row->getAttribute('total')];
        }

        $perDay = [];

        foreach (ActivityLog::query()->where('causer_type', $morph)->where('created_at', '>=', $since)->groupByRaw('date(created_at)')->selectRaw('date(created_at) as day, count(*) as total')->get() as $row) {
            $perDay[substr((string) $row->getAttribute('day'), 0, 10)] = (int) $row->getAttribute('total');
        }

        $daily = [];

        for ($day = $since->copy(); $day->lessThanOrEqualTo($now); $day->addDay()) {
            $daily[] = ['date' => $day->toDateString(), 'actions' => $perDay[$day->toDateString()] ?? 0];
        }

        return ['days' => $days, 'since' => $since->toDateString(), 'summary' => $summary, 'people' => $people, 'areas' => $areas, 'daily' => $daily];
    }
}
