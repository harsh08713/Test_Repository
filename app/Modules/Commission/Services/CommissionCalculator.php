<?php

namespace App\Modules\Commission\Services;

use App\Modules\Commission\Models\CommissionPlanVersion;
use App\Modules\Commission\Models\CommissionRule;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a scheme version pays for a period — the one place commission is worked out (brief §6.11). It writes nothing.
 *
 *  - **Sales**: the lines of **issued** invoices dated in the period, credited to the invoice's salesperson (`assigned_to`). A **cancelled** invoice counts for nothing; one cancelled after a run
 *    was approved comes out of the next calculation of that period (which pays the difference, negative if need be).
 *  - **Taxes**: the base is the line's **taxable value** — net of discount, **without GST** (and the invoice's round-off is not a line's).
 *  - **Returns and credit notes**: with `returns = deduct`, the lines of returns **approved** and dated in the period count **negative**, credited to the salesperson of the invoice they return,
 *    at the rate that rule gives today — the same convention as net revenue (`NetRevenueCalculator`). With `ignore`, they change nothing.
 *  - **Which rule**: the most specific one that matches — a rule naming the salesperson beats one naming their team (their team on the document's date), which beats one for everyone; among
 *    those, one for the line's product group beats one for a parent group, which beats one for every group. A line no rule matches pays nothing (and is still listed, at 0 %).
 *  - Commission = base × rate ÷ 100, rounded half away from zero to the paisa.
 *
 * Every read filters by the version's company explicitly: a calculation covers all the company's branches whoever runs it.
 */
final class CommissionCalculator
{
    /**
     * @return list<array{user_id: int, source: string, source_line_id: int, document_number: string, document_date: string, item_name: string, item_group_id: int|null,
     *                    base: string, rate_percent: string, commission_rule_id: int|null, commission: string}>
     */
    public function lines(CommissionPlanVersion $version, CarbonInterface $from, CarbonInterface $to): array
    {
        $companyId = (int) $version->company_id;
        $rules = CommissionRule::withoutGlobalScopes()->where('commission_plan_version_id', $version->id)->orderBy('id')->get();
        $parents = DB::table('item_groups')->where('company_id', $companyId)->pluck('parent_id', 'id')->map(fn ($p) => $p === null ? null : (int) $p)->all();

        $sold = DB::table('sales_invoice_items as l')
            ->join('sales_invoices as i', 'i.id', '=', 'l.sales_invoice_id')
            ->leftJoin('items as it', 'it.id', '=', 'l.item_id')
            ->where('i.company_id', $companyId)->where('i.status', 'issued')->whereNull('i.deleted_at')->whereNull('l.deleted_at')->whereNotNull('i.assigned_to')
            ->whereBetween('i.invoice_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('i.invoice_date')->orderBy('i.id')->orderBy('l.line_no')
            ->get(['l.id', 'i.invoice_number as number', 'i.invoice_date as day', 'i.assigned_to as person', 'l.item_name', 'it.item_group_id as grp', 'l.taxable_amount as base'])
            ->map(fn ($r) => ['source' => 'invoice', 'row' => $r, 'sign' => '1']);

        $returned = collect();

        if ($version->returns === 'deduct') {
            $returned = DB::table('sales_return_items as l')
                ->join('sales_returns as r', 'r.id', '=', 'l.sales_return_id')
                ->join('sales_invoices as i', 'i.id', '=', 'r.sales_invoice_id')
                ->leftJoin('items as it', 'it.id', '=', 'l.item_id')
                ->where('r.company_id', $companyId)->where('r.approval_status', 'approved')->whereNull('r.deleted_at')->whereNull('l.deleted_at')->whereNotNull('i.assigned_to')
                ->whereBetween('r.return_date', [$from->toDateString(), $to->toDateString()])
                ->orderBy('r.return_date')->orderBy('r.id')->orderBy('l.line_no')
                ->get(['l.id', 'r.return_number as number', 'r.return_date as day', 'i.assigned_to as person', 'l.item_name', 'it.item_group_id as grp', 'l.taxable_amount as base'])
                ->map(fn ($r) => ['source' => 'return', 'row' => $r, 'sign' => '-1']);
        }

        $teams = [];
        $out = [];

        foreach ($sold->concat($returned) as ['source' => $source, 'row' => $r, 'sign' => $sign]) {
            $person = (int) $r->person;
            $day = substr((string) $r->day, 0, 10);
            $team = $teams[$person.'@'.$day] ??= $this->teamOf($companyId, $person, $day);
            $group = $r->grp === null ? null : (int) $r->grp;
            $rule = $this->pick($rules, $person, $team, $this->chain($group, $parents));
            $base = bcmul(bcadd((string) $r->base, '0', 2), $sign, 2);
            $rate = $rule === null ? '0.0000' : bcadd((string) $rule->rate_percent, '0', 4);

            $out[] = [
                'user_id' => $person, 'source' => $source, 'source_line_id' => (int) $r->id, 'document_number' => (string) $r->number, 'document_date' => $day,
                'item_name' => (string) $r->item_name, 'item_group_id' => $group, 'base' => $base, 'rate_percent' => $rate, 'commission_rule_id' => $rule?->id,
                'commission' => self::commission($base, $rate),
            ];
        }

        return $out;
    }

    /**
     * The most specific rule for a line: the person (100) beats the team (50) beats everyone; then the nearest product group on the line's chain (its own group first); then the lower id.
     *
     * @param  Collection<int, CommissionRule>  $rules
     * @param  list<int>  $chain  the line's group, its parent, … up to the root
     */
    public function pick(Collection $rules, int $person, ?int $team, array $chain): ?CommissionRule
    {
        $best = null;
        $bestScore = -1;

        foreach ($rules as $rule) {
            if (($rule->user_id !== null && (int) $rule->user_id !== $person) || ($rule->sales_team_id !== null && (int) $rule->sales_team_id !== $team)) {
                continue;
            }

            $depth = $rule->item_group_id === null ? null : array_search((int) $rule->item_group_id, $chain, true);

            if ($rule->item_group_id !== null && $depth === false) {
                continue;
            }

            $score = ($rule->user_id !== null ? 100 : 0) + ($rule->sales_team_id !== null ? 50 : 0) + ($depth === null ? 0 : 40 - min((int) $depth, 39));

            if ($score > $bestScore) {
                $best = $rule;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** base × rate ÷ 100, half away from zero to the paisa. */
    public static function commission(string $base, string $rate): string
    {
        $raw = bcdiv(bcmul($base, $rate, 8), '100', 8);

        return bcadd($raw, bccomp($raw, '0', 8) < 0 ? '-0.005' : '0.005', 2);
    }

    /**
     * @param  array<int, int|null>  $parents  group id => its parent
     * @return list<int>
     */
    private function chain(?int $group, array $parents): array
    {
        $chain = [];

        while ($group !== null && ! in_array($group, $chain, true) && count($chain) < 40) {
            $chain[] = $group;
            $group = $parents[$group] ?? null;
        }

        return $chain;
    }

    private function teamOf(int $companyId, int $userId, string $day): ?int
    {
        $team = DB::table('sales_team_members')->where('company_id', $companyId)->where('user_id', $userId)->whereNull('deleted_at')->where('joined_on', '<=', $day)
            ->where(fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>=', $day))->value('sales_team_id');

        return $team === null ? null : (int) $team;
    }
}
