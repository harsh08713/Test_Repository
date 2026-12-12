<?php

namespace App\Modules\CRM\Services;

use App\Models\User;
use App\Modules\CRM\Models\Lead;
use App\Modules\CRM\Models\LeadAssignmentRule;
use App\Modules\CRM\Models\LeadSource;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one door for lead assignment rules, and the sweep that applies them (`crm:assign-leads`, every minute).
 *
 * A rule covers **one branch** and, optionally, some lead sources. Every lead that arrives in that branch's **pool** (no owner) after the rule was
 * switched on is given to the next person on the rule's list — in turn, or whoever has the fewest open leads — skipping people who are switched off,
 * do not work in the branch, may not be handed leads by the rule's owner, or are on approved leave today (`skip_on_leave`). The rules are tried in their
 * priority order; the first that can place a lead does.
 *
 * Nothing new decides who may own a lead: the hand-over is LeadTransferService's, **as the person who saved the rule** (they must hold `lead.assign`
 * and manage everyone on the list), only while the lead is still in the pool under its row lock (`onlyFromPool`), so a lead somebody took meanwhile
 * stays theirs. The rule's row lock keeps the turn order right when two sweeps overlap. A rule never takes a lead away from anybody.
 */
final class LeadAssigner
{
    public const METHODS = ['round_robin' => 'In turn', 'fewest_open' => 'Whoever has the fewest open leads'];

    public const MAX_MEMBERS = 30;

    /** Leads one rule looks at in one sweep. */
    private const BATCH = 200;

    public function __construct(
        private readonly LeadTransferService $transfers,
        private readonly SalesScope $scope,
        private readonly SalesTeamService $teams,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * Make or change a rule. The person saving it becomes the one it acts as. Switching a rule on (or making it) starts it from now: it gives out the
     * leads that arrive from then on, never the pool already waiting.
     *
     * @param  array<string, mixed>  $input  name, location_id, method, member_ids (in order), source_ids, priority, skip_on_leave, status, remarks
     *
     * @throws ValidationException keyed "rule.field"
     */
    public function save(?LeadAssignmentRule $rule, array $input, User $actor): LeadAssignmentRule
    {
        $this->mustAssign($actor);

        $text = fn (string $k): string => is_scalar($input[$k] ?? null) ? trim((string) $input[$k]) : '';
        $ids = fn (string $k): array => array_values(array_unique(array_map('intval', array_filter((array) ($input[$k] ?? []), fn ($v) => is_scalar($v) && ctype_digit((string) $v)))));
        $errors = [];

        $name = $text('name');
        if ($name === '' || mb_strlen($name) > 150) {
            $errors['rule.name'] = 'Give the rule a name (at most 150 characters).';
        }

        $locationId = $text('location_id');
        $location = ctype_digit($locationId) ? Location::query()->where('status', 'active')->find((int) $locationId) : null;
        if ($location === null) {
            $errors['rule.location_id'] = 'Choose a branch you work in.';
        }

        $method = $text('method');
        if (! array_key_exists($method, self::METHODS)) {
            $errors['rule.method'] = 'Choose how the leads are shared out.';
        }

        $priority = $text('priority') === '' ? 100 : (ctype_digit($text('priority')) ? (int) $text('priority') : -1);
        if ($priority < 1 || $priority > 999) {
            $errors['rule.priority'] = 'The order is a number from 1 to 999 (the lowest is tried first).';
        }

        $status = $text('status') === 'inactive' ? 'inactive' : 'active';
        $remarks = $text('remarks');
        if (mb_strlen($remarks) > 1000) {
            $errors['rule.remarks'] = 'The remarks may not be longer than 1000 characters.';
        }

        $sources = $ids('source_ids');
        if ($sources !== [] && LeadSource::query()->whereKey($sources)->count() !== count($sources)) {
            $errors['rule.source_ids'] = 'Choose lead sources of this company.';
        }

        $members = $ids('member_ids');
        if ($members === [] || count($members) > self::MAX_MEMBERS) {
            $errors['rule.member_ids'] = 'Put between 1 and '.self::MAX_MEMBERS.' people on the list.';
        } elseif ($location !== null) {
            $problem = $this->memberProblem($members, (int) $location->getKey(), $actor);
            if ($problem !== null) {
                $errors['rule.member_ids'] = $problem;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        /** @var Location $location */
        return DB::transaction(function () use ($rule, $name, $location, $method, $priority, $status, $remarks, $sources, $members, $input, $actor) {
            $rule ??= new LeadAssignmentRule;
            $switchedOn = ! $rule->exists || ($status === 'active' && $rule->status !== 'active');

            $rule->fill(['name' => $name, 'method' => $method, 'priority' => $priority, 'status' => $status, 'remarks' => $remarks === '' ? null : $remarks,
                'skip_on_leave' => filter_var($input['skip_on_leave'] ?? true, FILTER_VALIDATE_BOOLEAN)]);
            $rule->forceFill([
                'location_id' => $location->getKey(), 'source_ids' => $sources === [] ? null : $sources, 'member_ids' => $members, 'run_as' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
            ]);

            if ($switchedOn) {
                $rule->forceFill(['starts_at' => now(), 'last_problem' => null, 'last_problem_at' => null]);
            }

            if (! $rule->exists) {
                $rule->forceFill(['created_by' => $actor->getKey()]);
            }

            $rule->save();

            return $rule->refresh();
        });
    }

    /** Take a rule away (soft delete; its history stays in the audit log). */
    public function delete(LeadAssignmentRule $rule, User $actor): void
    {
        $this->mustAssign($actor);
        $rule->forceFill(['updated_by' => $actor->getKey()])->save();
        $rule->delete();
    }

    /**
     * The sweep: every active rule of every company.
     *
     * @return int leads given out
     */
    public function run(?CarbonInterface $now = null): int
    {
        $given = 0;
        $companies = LeadAssignmentRule::withoutGlobalScopes(Tenancy::SCOPES)->where('status', 'active')->distinct()->pluck('company_id');

        foreach ($companies as $companyId) {
            $given += (int) $this->tenant->withCompany((int) $companyId, fn () => $this->runRules(
                LeadAssignmentRule::query()->where('status', 'active')->orderBy('priority')->orderBy('id')->get(), $now,
            ));
        }

        return $given;
    }

    /**
     * Apply these rules, in order, to the leads waiting in their branches' pools.
     *
     * @param  Collection<int, LeadAssignmentRule>  $rules
     * @return int leads given out
     */
    public function runRules(Collection $rules, ?CarbonInterface $now = null): int
    {
        $now ??= now();
        $given = 0;
        $tried = [];

        foreach ($rules as $rule) {
            $leads = Lead::query()->open()->whereNull('assigned_to')->where('location_id', $rule->location_id)
                ->where('created_at', '>=', $rule->starts_at)->where('created_at', '<=', $now)
                ->when(! empty($rule->source_ids), fn ($q) => $q->whereIn('lead_source_id', (array) $rule->source_ids))
                ->orderBy('created_at')->orderBy('id')->limit(self::BATCH)->pluck('id');

            foreach ($leads as $leadId) {
                if (isset($tried[(int) $leadId])) {
                    continue;   // an earlier rule has already had its turn at this lead
                }

                if ($this->assignOne($rule, (int) $leadId, $now)) {
                    $tried[(int) $leadId] = true;
                    $given++;
                }
            }
        }

        return $given;
    }

    /** Give one pool lead to the next person on the rule's list who can take it. */
    private function assignOne(LeadAssignmentRule $rule, int $leadId, CarbonInterface $now): bool
    {
        return DB::transaction(function () use ($rule, $leadId, $now) {
            $locked = LeadAssignmentRule::query()->lockForUpdate()->find($rule->getKey());

            if ($locked === null || ! $locked->isActive()) {
                return false;
            }

            $actor = User::query()->where('is_active', true)->find($locked->run_as);

            if ($actor === null || ! $actor->can('lead.assign')) {
                $this->problem($locked, 'The person this rule acts as can no longer hand out leads: someone who may should save it again.', $now);

                return false;
            }

            $refusals = [];

            foreach ($this->candidates($locked, $actor, $now) as $userId) {
                try {
                    $this->transfers->transfer([$leadId], $userId, "Given out automatically by the rule “{$locked->name}”", $actor, false, onlyFromPool: true);
                } catch (ValidationException $e) {
                    $message = implode(' ', $e->validator->errors()->all());

                    if (str_contains($message, LeadTransferService::ALREADY_TAKEN)) {
                        return false;   // somebody took it meanwhile: it stays theirs
                    }

                    $refusals[] = $message;

                    continue;
                }

                $locked->forceFill(['last_user_id' => $userId, 'last_assigned_at' => $now, 'assigned_count' => $locked->assigned_count + 1,
                    'last_problem' => null, 'last_problem_at' => null])->saveQuietly();

                return true;
            }

            $this->problem($locked, $refusals === [] ? 'Nobody on the list could take a lead (switched off, away on leave or no longer in the branch).' : 'Nobody on the list could take a lead: '.mb_substr($refusals[0], 0, 400), $now);

            return false;
        });
    }

    /**
     * Who on the rule's list may take a lead now, in the order to try them: after the last person given one (in turn), or the fewest open leads first.
     *
     * @return list<int>
     */
    private function candidates(LeadAssignmentRule $rule, User $actor, CarbonInterface $now): array
    {
        $members = array_map('intval', (array) $rule->member_ids);   // kept as JSON: a list, its ids maybe strings
        $active = User::query()->whereKey($members)->where('is_active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $away = $rule->skip_on_leave ? $this->onLeave($members, $now) : [];

        $able = array_values(array_filter($members, fn (int $id) => in_array($id, $active, true) && ! in_array($id, $away, true)
            && ($id === (int) $actor->getKey() || $this->scope->manages($actor, $id))));

        if ($able === []) {
            return [];
        }

        if ($rule->method === 'fewest_open') {
            $open = Lead::query()->open()->whereIn('assigned_to', $able)->toBase()->selectRaw('assigned_to, count(*) as n')->groupBy('assigned_to')->pluck('n', 'assigned_to');
            $order = array_flip($able);
            usort($able, fn (int $a, int $b) => [(int) ($open[$a] ?? 0), $order[$a]] <=> [(int) ($open[$b] ?? 0), $order[$b]]);

            return $able;
        }

        // in turn: start after the last person given a lead, wrapping round
        $last = $rule->last_user_id === null ? false : array_search((int) $rule->last_user_id, $members, true);
        $start = $last === false ? 0 : $last + 1;
        $rotated = [...array_slice($members, $start), ...array_slice($members, 0, $start)];

        return array_values(array_filter($rotated, fn (int $id) => in_array($id, $able, true)));
    }

    /**
     * Of these people, the ones on approved leave today (through their employee file).
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    private function onLeave(array $userIds, CarbonInterface $now): array
    {
        $employees = Employee::query()->whereIn('user_id', $userIds)->pluck('user_id', 'id');

        if ($employees->isEmpty()) {
            return [];
        }

        return LeaveRequest::query()->where('state', 'approved')->whereIn('employee_id', $employees->keys())
            ->whereDate('from_date', '<=', $now->toDateString())->whereDate('to_date', '>=', $now->toDateString())
            ->pluck('employee_id')->map(fn ($id) => (int) $employees[$id])->unique()->values()->all();
    }

    /** @param  list<int>  $members */
    private function memberProblem(array $members, int $locationId, User $actor): ?string
    {
        $staff = $this->teams->staff();
        $company = (int) $this->tenant->activeCompanyId();

        foreach ($members as $id) {
            $user = array_key_exists($id, $staff) ? User::query()->find($id) : null;
            $name = $staff[$id] ?? 'Someone';

            if ($user === null) {
                return 'Everyone on the list must be an active user of this company.';
            }

            if ($id !== (int) $actor->getKey() && ! $this->scope->manages($actor, $id)) {
                return "{$name} is not on a team you manage, so you cannot hand them leads.";
            }

            $branches = $this->tenant->accessibleLocationIdsFor($user, $company);

            if ($branches !== null && ! in_array($locationId, $branches, true)) {
                return "{$name} does not work in that branch.";
            }

            if (! $user->can('lead.edit')) {
                return "{$name} does not work on leads.";
            }
        }

        return null;
    }

    /** Rules hand leads out, so making and changing one is for whoever may hand leads out. */
    private function mustAssign(User $actor): void
    {
        if (! $actor->can('lead.assign')) {
            throw new AuthorizationException('Only someone who hands out leads may set up how they are given out.');
        }
    }

    private function problem(LeadAssignmentRule $rule, string $text, CarbonInterface $now): void
    {
        $rule->forceFill(['last_problem' => mb_substr($text, 0, 500), 'last_problem_at' => $now])->saveQuietly();
    }
}
