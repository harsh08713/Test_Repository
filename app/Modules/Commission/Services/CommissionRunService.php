<?php

namespace App\Modules\Commission\Services;

use App\Models\User;
use App\Modules\Commission\Models\CommissionPlan;
use App\Modules\Commission\Models\CommissionPlanVersion;
use App\Modules\Commission\Models\CommissionRun;
use App\Modules\Commission\Models\CommissionRunLine;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Shared\Services\ApprovalService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The one door for commission runs: **calculate** a scheme for a period (the published version that covers it, `CommissionCalculator`), and **submit** a run for approval. A run is versioned
 * per scheme and period:
 *
 *  - calculating again while the previous run is a draft or rejected **supersedes** it (kept, marked superseded);
 *  - while one is **waiting for approval**, calculating is refused — decide it first;
 *  - once one is **approved**, calculating again is an **adjustment**: the new run holds the whole period again and pays only the difference from the last approved run (`payable_amount`, per
 *    person on its page) — negative when an invoice was cancelled or a return came in after the approval.
 *
 * Every run keeps the version it used. The scheme's row is locked first, so two calculations of the same period queue. Needs `commission.create` (and the run is seen only with `commission.view_all`).
 */
final class CommissionRunService
{
    public function __construct(private readonly CommissionCalculator $calculator, private readonly ApprovalService $approvals) {}

    /** @throws ValidationException|FieldRuleException|AuthorizationException */
    public function calculate(CommissionPlan $plan, string $from, string $to, User $actor): CommissionRun
    {
        Gate::forUser($actor)->authorize('create', CommissionRun::class);
        abort_unless($actor->can('commission.view_all'), 403);

        [$start, $end] = $this->period($from, $to);

        return DB::transaction(function () use ($plan, $start, $end, $actor) {
            $locked = CommissionPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'active') {
                throw new FieldRuleException('This scheme is switched off.');
            }

            $version = CommissionPlanVersion::query()->where('commission_plan_id', $locked->id)->where('state', 'published')
                ->where('effective_from', '<=', $start->toDateString())->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $end->toDateString()))
                ->orderByDesc('version')->first();

            if ($version === null) {
                throw ValidationException::withMessages(['period' => 'No published version of this scheme covers the whole period: publish one, or choose a period inside one version’s dates.']);
            }

            $runs = CommissionRun::query()->where('commission_plan_id', $locked->id)->where('period_from', $start->toDateString())->where('period_to', $end->toDateString())
                ->lockForUpdate()->get();

            if ($runs->contains(fn (CommissionRun $r) => $r->isCurrent() && $r->isPendingApproval())) {
                throw new FieldRuleException('A run of this period is waiting for approval: decide it first.');
            }

            foreach ($runs->filter(fn (CommissionRun $r) => $r->isCurrent() && $r->isEditableByWorkflow()) as $old) {
                $old->forceFill(['state' => 'superseded', 'updated_by' => $actor->getKey()])->save();
            }

            $approved = $runs->filter(fn (CommissionRun $r) => $r->isApproved())->sortByDesc('run_version')->first();
            $lines = $this->calculator->lines($version, $start, $end);
            $base = array_reduce($lines, fn (string $sum, array $l) => bcadd($sum, $l['base'], 2), '0.00');
            $commission = array_reduce($lines, fn (string $sum, array $l) => bcadd($sum, $l['commission'], 2), '0.00');
            $before = $approved === null ? '0.00' : bcadd((string) $approved->commission_amount, '0', 2);
            $number = (int) ($runs->max('run_version') ?? 0) + 1;

            $run = new CommissionRun;
            $run->forceFill([
                'company_id' => $locked->company_id, 'run_number' => $this->number($locked, $start, $end, $number), 'commission_plan_id' => $locked->id,
                'commission_plan_version_id' => $version->id, 'period_from' => $start->toDateString(), 'period_to' => $end->toDateString(), 'run_version' => $number, 'state' => 'current',
                'base_amount' => $base, 'commission_amount' => $commission, 'already_approved' => $before, 'payable_amount' => bcsub($commission, $before, 2),
                'calculated_at' => now(), 'calculated_by' => $actor->getKey(), 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ])->save();

            foreach (array_chunk($lines, 500) as $chunk) {
                CommissionRunLine::query()->insert(array_map(fn (array $l) => $l + ['company_id' => $locked->company_id, 'commission_run_id' => $run->id], $chunk));
            }

            activity('commission')->causedBy($actor)->performedOn($run)->event('calculated')
                ->withProperties(['version' => $version->version, 'lines' => count($lines), 'commission' => $commission, 'payable' => $run->payable_amount])->log('Commission calculated');

            return $run->refresh();
        });
    }

    /** Send a run for approval (maker–checker: the approval engine does not let its maker decide it). */
    public function submit(CommissionRun $run, User $actor): void
    {
        Gate::forUser($actor)->authorize('submit', $run);
        $this->approvals->submit($run, $actor);
    }

    /**
     * Each person's share of a run, and what the last approved run of the same scheme and period gave them before (an adjustment run pays the difference).
     *
     * @return list<array{user_id: int, base: string, commission: string, before: string, payable: string}>
     */
    public function people(CommissionRun $run): array
    {
        $mine = $this->totals((int) $run->id);
        $previous = CommissionRun::query()->where('commission_plan_id', $run->commission_plan_id)->where('period_from', $run->period_from->toDateString())
            ->where('period_to', $run->period_to->toDateString())->where('run_version', '<', $run->run_version)->where('approval_status', 'approved')
            ->orderByDesc('run_version')->value('id');
        $before = $previous === null ? [] : $this->totals((int) $previous);

        $out = [];

        foreach (array_unique([...array_keys($mine), ...array_keys($before)]) as $userId) {
            $base = $mine[$userId]['base'] ?? '0.00';
            $commission = $mine[$userId]['commission'] ?? '0.00';
            $was = $before[$userId]['commission'] ?? '0.00';
            $out[] = ['user_id' => (int) $userId, 'base' => $base, 'commission' => $commission, 'before' => $was, 'payable' => bcsub($commission, $was, 2)];
        }

        usort($out, fn (array $a, array $b) => bccomp($b['commission'], $a['commission'], 2) ?: $a['user_id'] <=> $b['user_id']);

        return $out;
    }

    /** @return array<int, array{base: string, commission: string}> */
    private function totals(int $runId): array
    {
        return CommissionRunLine::query()->where('commission_run_id', $runId)->toBase()->groupBy('user_id')
            ->selectRaw('user_id, coalesce(sum(base), 0) as base, coalesce(sum(commission), 0) as commission')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->user_id => ['base' => bcadd((string) $r->base, '0', 2), 'commission' => bcadd((string) $r->commission, '0', 2)]])->all();
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     *
     * @throws ValidationException
     */
    private function period(string $from, string $to): array
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($from));
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($to));

        if ($start === false || $end === false || $start->format('Y-m-d') !== trim($from) || $end->format('Y-m-d') !== trim($to) || $end < $start) {
            throw ValidationException::withMessages(['period' => 'Give the first and last day of the period (the last on or after the first).']);
        }

        if ($start->diff($end)->days > 366) {
            throw ValidationException::withMessages(['period' => 'A run covers at most a year.']);
        }

        if ($end->format('Y-m-d') >= now()->toDateString()) {
            throw ValidationException::withMessages(['period' => 'A period that has not ended yet cannot be calculated (today is not over).']);
        }

        return [CarbonImmutable::instance($start), CarbonImmutable::instance($end)];
    }

    private function number(CommissionPlan $plan, CarbonImmutable $start, CarbonImmutable $end, int $version): string
    {
        $wholeMonth = $start->day === 1 && $end->isSameMonth($start) && $end->day === $start->daysInMonth;

        return $plan->code.'/'.($wholeMonth ? $start->format('Y-m') : $start->format('Ymd').'-'.$end->format('Ymd')).'/v'.$version;
    }
}
