<?php

namespace App\Modules\Commission\Services;

use App\Models\User;
use App\Modules\Commission\Models\CommissionPlan;
use App\Modules\Commission\Models\CommissionPlanVersion;
use App\Modules\Commission\Models\CommissionRule;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\CRM\Models\SalesTeam;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one door for incentive schemes: **create** a scheme (with its first draft version), start a **new draft** (a copy of the latest version), **save** a draft's dates, returns rule and
 * rates, and **publish** it — after which it never changes (`CommissionPlanVersion` refuses), so every run can be traced to the rules it used. Two published versions of a scheme may not cover
 * the same day. Takes the scheme's row lock first. Needs `commission.edit`.
 */
final class CommissionPlanService
{
    public const MAX_RULES = 200;

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  array<string, mixed>  $input  code, name, remarks
     *
     * @throws ValidationException
     */
    public function create(array $input, User $actor): CommissionPlan
    {
        abort_unless($actor->can('commission.edit'), 403);

        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['name'] ?? '')));
        $errors = [];

        if (preg_match('/^[A-Z0-9][A-Z0-9._\/-]{0,19}$/', $code) !== 1) {
            $errors['code'] = 'A code of up to 20 letters, digits and . _ - /.';
        } elseif (CommissionPlan::withTrashed()->where('code', $code)->exists()) {
            $errors['code'] = 'That code is already a scheme.';
        }

        if (mb_strlen($name) < 3 || mb_strlen($name) > 150) {
            $errors['name'] = 'Name the scheme (3 to 150 characters).';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($code, $name, $input, $actor) {
            $plan = new CommissionPlan(['code' => $code, 'name' => $name, 'remarks' => trim((string) ($input['remarks'] ?? '')) ?: null, 'status' => 'active']);
            $plan->forceFill(['company_id' => (int) $this->tenant->activeCompanyId(), 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey()])->save();
            $this->newVersion($plan, $actor);

            return $plan->refresh();
        });
    }

    /** Start the next version as a draft: a copy of the latest version's rules, from the day after it ends (or today). @throws FieldRuleException */
    public function draft(CommissionPlan $plan, User $actor): CommissionPlanVersion
    {
        abort_unless($actor->can('commission.edit'), 403);

        return DB::transaction(function () use ($plan, $actor) {
            $locked = CommissionPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();

            if (CommissionPlanVersion::query()->where('commission_plan_id', $locked->id)->where('state', 'draft')->exists()) {
                throw new FieldRuleException('This scheme already has a draft version: finish or change that one.');
            }

            return $this->newVersion($locked, $actor);
        });
    }

    /**
     * @param  array<string, mixed>  $input  effective_from, effective_to (blank: open), returns (deduct|ignore), notes, rules => [[user_id, sales_team_id, item_group_id, rate_percent], …]
     *
     * @throws ValidationException|FieldRuleException
     */
    public function save(CommissionPlanVersion $version, array $input, User $actor): CommissionPlanVersion
    {
        abort_unless($actor->can('commission.edit'), 403);
        $data = $this->validated($input);

        return DB::transaction(function () use ($version, $data) {
            CommissionPlan::query()->whereKey($version->commission_plan_id)->lockForUpdate()->firstOrFail();
            $fresh = CommissionPlanVersion::query()->whereKey($version->getKey())->lockForUpdate()->firstOrFail();

            if (! $fresh->isDraft()) {
                throw new FieldRuleException('A published version never changes: make a new version.');
            }

            $fresh->forceFill($data['header'])->save();
            CommissionRule::query()->where('commission_plan_version_id', $fresh->id)->get()->each->delete();

            foreach ($data['rules'] as $rule) {
                $row = new CommissionRule;
                $row->forceFill($rule + ['company_id' => $fresh->company_id, 'commission_plan_version_id' => $fresh->id])->save();
            }

            return $fresh->refresh();
        });
    }

    /** @throws FieldRuleException */
    public function publish(CommissionPlanVersion $version, User $actor): CommissionPlanVersion
    {
        abort_unless($actor->can('commission.edit'), 403);

        return DB::transaction(function () use ($version, $actor) {
            CommissionPlan::query()->whereKey($version->commission_plan_id)->lockForUpdate()->firstOrFail();
            $fresh = CommissionPlanVersion::query()->whereKey($version->getKey())->lockForUpdate()->firstOrFail();

            if (! $fresh->isDraft()) {
                throw new FieldRuleException('This version is already published.');
            }

            if (CommissionRule::query()->where('commission_plan_version_id', $fresh->id)->doesntExist()) {
                throw new FieldRuleException('Add at least one rate before publishing.');
            }

            $to = $fresh->effective_to?->toDateString() ?? '9999-12-31';
            $overlap = CommissionPlanVersion::query()->where('commission_plan_id', $fresh->commission_plan_id)->where('state', 'published')
                ->where('effective_from', '<=', $to)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $fresh->effective_from->toDateString()))->first();

            if ($overlap !== null) {
                throw new FieldRuleException('Version '.$overlap->version.' already covers some of these days ('.$overlap->label().'): end it first with a new version of its own, or start this one later.');
            }

            $fresh->forceFill(['state' => 'published', 'published_by' => $actor->getKey(), 'published_at' => now()])->save();
            activity('commission')->causedBy($actor)->performedOn($fresh->plan()->firstOrFail())->event('version_published')
                ->withProperties(['version' => $fresh->version, 'from' => $fresh->effective_from->toDateString(), 'to' => $fresh->effective_to?->toDateString()])->log('Commission plan version published');

            return $fresh->refresh();
        });
    }

    private function newVersion(CommissionPlan $plan, User $actor): CommissionPlanVersion
    {
        $latest = CommissionPlanVersion::query()->where('commission_plan_id', $plan->id)->orderByDesc('version')->first();
        $version = new CommissionPlanVersion;
        $version->forceFill([
            'company_id' => $plan->company_id, 'commission_plan_id' => $plan->id, 'version' => ($latest->version ?? 0) + 1, 'state' => 'draft',
            'effective_from' => $latest?->effective_to?->copy()->addDay()->toDateString() ?? now()->startOfMonth()->toDateString(), 'returns' => $latest->returns ?? 'deduct', 'created_by' => $actor->getKey(),
        ])->save();

        foreach ($latest === null ? [] : $latest->rules as $rule) {
            $copy = new CommissionRule;
            $copy->forceFill(['company_id' => $plan->company_id, 'commission_plan_version_id' => $version->id, 'user_id' => $rule->user_id, 'sales_team_id' => $rule->sales_team_id,
                'item_group_id' => $rule->item_group_id, 'rate_percent' => $rule->rate_percent])->save();
        }

        return $version;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{header: array<string, mixed>, rules: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    private function validated(array $input): array
    {
        $errors = [];
        $from = $this->date((string) ($input['effective_from'] ?? ''));
        $toText = trim((string) ($input['effective_to'] ?? ''));
        $to = $toText === '' ? null : $this->date($toText);

        if ($from === null) {
            $errors['effective_from'] = 'Say from which day the rates apply.';
        }

        if ($toText !== '' && ($to === null || ($from !== null && $to < $from))) {
            $errors['effective_to'] = 'The last day must be a date on or after the first, or blank.';
        }

        $returns = (string) ($input['returns'] ?? 'deduct');

        if (! array_key_exists($returns, CommissionPlanVersion::RETURNS)) {
            $errors['returns'] = 'Say how returns count.';
        }

        $members = DB::table('company_user')->where('company_id', (int) $this->tenant->activeCompanyId())->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $rules = [];
        $seen = [];

        foreach (array_values((array) ($input['rules'] ?? [])) as $i => $row) {
            $row = (array) $row;
            $user = is_numeric($row['user_id'] ?? null) ? (int) $row['user_id'] : null;
            $team = is_numeric($row['sales_team_id'] ?? null) ? (int) $row['sales_team_id'] : null;
            $group = is_numeric($row['item_group_id'] ?? null) ? (int) $row['item_group_id'] : null;
            $rate = trim((string) ($row['rate_percent'] ?? ''));

            if ($user === null && $team === null && $group === null && $rate === '') {
                continue;   // an empty row
            }

            if ($user !== null && ! in_array($user, $members, true)) {
                $errors["rules.{$i}.user_id"] = 'Choose someone of this company.';
            }

            if ($team !== null && SalesTeam::query()->whereKey($team)->doesntExist()) {
                $errors["rules.{$i}.sales_team_id"] = 'Choose one of the company’s teams.';
            }

            if ($group !== null && ItemGroup::query()->whereKey($group)->doesntExist()) {
                $errors["rules.{$i}.item_group_id"] = 'Choose one of the company’s product groups.';
            }

            if (preg_match('/^\d{1,3}(\.\d{1,4})?$/', $rate) !== 1 || bccomp($rate, '100', 4) > 0) {
                $errors["rules.{$i}.rate_percent"] = 'A rate from 0 to 100 %, up to 4 decimals.';
            }

            $key = ($user ?? '-').':'.($team ?? '-').':'.($group ?? '-');

            if (isset($seen[$key])) {
                $errors["rules.{$i}.rate_percent"] = 'Another rate is for the same person, team and group.';
            }

            $seen[$key] = true;
            $rules[] = ['user_id' => $user, 'sales_team_id' => $team, 'item_group_id' => $group, 'rate_percent' => $rate];
        }

        if (count($rules) > self::MAX_RULES) {
            $errors['rules'] = 'A version holds at most '.self::MAX_RULES.' rates.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'header' => ['effective_from' => $from, 'effective_to' => $to, 'returns' => $returns, 'notes' => trim((string) ($input['notes'] ?? '')) === '' ? null : mb_substr(trim((string) $input['notes']), 0, 500)],
            'rules' => $rules,
        ];
    }

    private function date(string $value): ?string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));

        return $parsed !== false && $parsed->format('Y-m-d') === trim($value) ? $parsed->format('Y-m-d') : null;
    }
}
