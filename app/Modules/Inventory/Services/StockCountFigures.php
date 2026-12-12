<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The only place a stock count's figures are worked out (FORMULAS.md `stock_count.*`): the difference of a line, its value, the count's totals, how
 * accurate the books were, what moved after the count began and what the stock ledger actually posted. Read-only: it writes nothing.
 *
 *  - **difference** = counted − book (in the item's base unit); none until the line is counted.
 *  - **value** = difference × the line's unit cost, rounded to the paisa (half away from zero); none when the line has no cost. It is an *estimate*
 *    at the cost when the line was made: a shortage is posted at the pool's average on the day it is posted (StockService), which may differ.
 *  - **accuracy** = counted lines with no difference ÷ counted lines × 100.
 *
 * The SQL expressions are public so a report reads the same formula instead of writing a second one.
 */
final class StockCountFigures
{
    public const DIFFERENCE_SQL = '(stock_count_lines.counted_quantity - stock_count_lines.book_quantity)';

    public const VALUE_SQL = 'ROUND((stock_count_lines.counted_quantity - stock_count_lines.book_quantity) * stock_count_lines.unit_cost, 2)';

    /**
     * The count's totals. Money and quantities are decimal strings; `accuracy` is null until a line is counted.
     *
     * @return array{lines: int, counted: int, uncounted: int, differing: int, recounted: int, uncosted: int, shortage_value: string, excess_value: string, net_value: string, gross_value: string, accuracy: string|null}
     */
    public function summary(StockCount|int $count): array
    {
        $id = $count instanceof StockCount ? (int) $count->getKey() : $count;
        $value = self::VALUE_SQL;

        $row = DB::table('stock_count_lines')->where('stock_count_id', $id)->selectRaw(
            'count(*) as lines_total,
             coalesce(sum(counted_quantity is not null), 0) as counted,
             coalesce(sum(counted_quantity is not null and counted_quantity <> book_quantity), 0) as differing,
             coalesce(sum(first_counted_quantity is not null), 0) as recounted,
             coalesce(sum(counted_quantity is not null and counted_quantity <> book_quantity and unit_cost is null), 0) as uncosted,
             coalesce(sum(case when '.$value.' < 0 then -'.$value.' else 0 end), 0) as shortage,
             coalesce(sum(case when '.$value.' > 0 then '.$value.' else 0 end), 0) as excess'
        )->first();

        $lines = (int) ($row->lines_total ?? 0);
        $counted = (int) ($row->counted ?? 0);
        $differing = (int) ($row->differing ?? 0);
        $shortage = bcadd((string) ($row->shortage ?? '0'), '0', 2);
        $excess = bcadd((string) ($row->excess ?? '0'), '0', 2);

        return [
            'lines' => $lines, 'counted' => $counted, 'uncounted' => $lines - $counted, 'differing' => $differing,
            'recounted' => (int) ($row->recounted ?? 0), 'uncosted' => (int) ($row->uncosted ?? 0),
            'shortage_value' => $shortage, 'excess_value' => $excess,
            'net_value' => bcsub($excess, $shortage, 2), 'gross_value' => bcadd($excess, $shortage, 2),
            'accuracy' => $counted === 0 ? null : bcadd(bcdiv(bcmul((string) ($counted - $differing), '100', 6), (string) $counted, 6), '0.05', 1),
        ];
    }

    /**
     * The lines of a count with their difference and value worked out (columns `difference`, `variance_value`), through the branch scope.
     *
     * @return Builder<StockCountLine>
     */
    public function lines(StockCount $count): Builder
    {
        return StockCountLine::query()->where('stock_count_lines.stock_count_id', $count->getKey())
            ->select('stock_count_lines.*')
            ->selectRaw(self::DIFFERENCE_SQL.' as difference')
            ->selectRaw(self::VALUE_SQL.' as variance_value');
    }

    /**
     * Narrow lines to those worth counting again: a difference beyond `$percent` of the book quantity, or anything found where the books had none.
     *
     * @param  Builder<StockCountLine>  $query
     * @return Builder<StockCountLine>
     */
    public function needingRecount(Builder $query, int $percent): Builder
    {
        return $query->whereNotNull('stock_count_lines.counted_quantity')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('stock_count_lines.book_quantity', 0)->where('stock_count_lines.counted_quantity', '>', 0))
            ->orWhere(fn ($w) => $w->where('stock_count_lines.book_quantity', '>', 0)
                ->whereRaw('abs('.self::DIFFERENCE_SQL.') * 100 > stock_count_lines.book_quantity * ?', [max(0, $percent)])));
    }

    /**
     * How many lines' stock moved (a receipt, an issue, a transfer…) after their book figure was taken — the count is the stock at that moment, so
     * an approver should know. The count's own posting is not counted.
     */
    public function movedSince(StockCount $count): int
    {
        return (int) DB::table('stock_count_lines as l')->where('l.stock_count_id', $count->getKey())
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('stock_movements as m')
                ->whereColumn('m.company_id', 'l.company_id')->whereColumn('m.location_id', 'l.location_id')->whereColumn('m.item_id', 'l.item_id')
                ->whereRaw('coalesce(m.batch_id, 0) = l.batch_key')->whereColumn('m.moved_at', '>', 'l.book_taken_at')
                ->whereRaw("not (m.source_type <=> 'stock_count' and m.source_id <=> l.stock_count_id)"))
            ->count();
    }

    /**
     * What the stock ledger holds for the count once it is posted: the value found and the value lost, at the costs the ledger used.
     *
     * @return array{found_value: string, lost_value: string, movements: int}
     */
    public function posted(StockCount $count): array
    {
        $row = DB::table('stock_movements')->where('company_id', $count->company_id)->where('source_type', 'stock_count')->where('source_id', $count->getKey())
            ->selectRaw('count(*) as n, coalesce(sum(case when value > 0 then value else 0 end), 0) as found, coalesce(sum(case when value < 0 then -value else 0 end), 0) as lost')
            ->first();

        return ['found_value' => bcadd((string) ($row->found ?? '0'), '0', 2), 'lost_value' => bcadd((string) ($row->lost ?? '0'), '0', 2), 'movements' => (int) ($row->n ?? 0)];
    }
}
