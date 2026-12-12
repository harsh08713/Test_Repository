<?php

namespace App\Modules\Tenders\Services;

use App\Modules\Tenders\Enums\TenderStage;
use App\Modules\Tenders\Models\Tender;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The tender figures — the only place they are worked out (the list's summary, the reports' summaries). Read-only, through the branch-scoped Tender model, so a
 * person counts only the tenders of the branches they work in.
 *
 *  - **Open**: not yet won, lost, disqualified, dropped or cancelled. **Due soon**: still to go in, closing within 7 days (Tender::scopeDueSoon).
 *  - **Under evaluation**: submitted, at technical or price evaluation — their bid totals (with GST).
 *  - **EMD with buyers**: paid and not yet refunded or forfeited (Tender::scopeEmdOutstanding).
 *  - **Won this year**: won with a supply order dated in the financial year (April–March), and its value.
 *  - **Win rate**: won ÷ (won + lost + disqualified), decided in the financial year — dropped and cancelled tenders are not a contest and are left out.
 */
final class TenderFigures
{
    /** @return array{open: int, due_soon: int, evaluating: int, evaluating_value: string, emd_count: int, emd_value: string, won: int, won_value: string, decided: int, win_rate: string|null, fy_label: string} */
    public function summary(CarbonInterface $now): array
    {
        [$from, $to] = $this->financialYear($now);
        $base = static fn () => Tender::query();

        $evaluating = $base()->whereIn('stage', ['submitted', 'technical', 'financial'])->toBase()->selectRaw('count(*) as n, coalesce(sum(bid_total), 0) as v')->first();
        $emd = $base()->emdOutstanding()->toBase()->selectRaw('count(*) as n, coalesce(sum(emd_amount), 0) as v')->first();
        $won = $base()->where('stage', 'won')->whereBetween('award_date', [$from->toDateString(), $to->toDateString()])->toBase()->selectRaw('count(*) as n, coalesce(sum(award_value), 0) as v')->first();
        $decided = $base()->whereIn('stage', ['won', 'lost', 'disqualified'])->whereBetween('stage_at', [$from, $to->endOfDay()])->toBase()
            ->selectRaw("count(*) as n, sum(case when stage = 'won' then 1 else 0 end) as w")->first();

        $decidedCount = (int) ($decided->n ?? 0);

        return [
            'open' => $base()->whereIn('stage', TenderStage::open())->count(),
            'due_soon' => $base()->dueSoon($now)->count(),
            'evaluating' => (int) ($evaluating->n ?? 0),
            'evaluating_value' => bcadd((string) ($evaluating->v ?? '0'), '0', 2),
            'emd_count' => (int) ($emd->n ?? 0),
            'emd_value' => bcadd((string) ($emd->v ?? '0'), '0', 2),
            'won' => (int) ($won->n ?? 0),
            'won_value' => bcadd((string) ($won->v ?? '0'), '0', 2),
            'decided' => $decidedCount,
            'win_rate' => $decidedCount === 0 ? null : bcdiv(bcmul((string) ($decided->w ?? 0), '100', 2), (string) $decidedCount, 1),
            'fy_label' => $from->format('Y').'-'.$to->format('y'),
        ];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the Indian financial year (1 April – 31 March) that holds `$now` */
    public function financialYear(CarbonInterface $now): array
    {
        $year = $now->month >= 4 ? $now->year : $now->year - 1;

        return [CarbonImmutable::create($year, 4, 1)->startOfDay(), CarbonImmutable::create($year + 1, 3, 31)->startOfDay()];
    }
}
