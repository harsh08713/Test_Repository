<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Inventory\Models\StockCountLine;
use App\Modules\Inventory\Services\StockCountFigures;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every counted line of the stock counts a person may see: what the books said, what was found, the difference and its value (StockCountFigures' own
 * formula). A blind count still being counted is left out — its book figures are not shown to anybody until counting is finished — and so is a cancelled one.
 */
final class StockCountVariances extends Report
{
    public function key(): string
    {
        return 'stock-count-variances';
    }

    public function title(): string
    {
        return 'Stock count differences';
    }

    public function description(): string
    {
        return 'Line by line, what the books said and what the stock count found, the difference and its estimated value, and whether it has been posted to stock.';
    }

    public function group(): string
    {
        return 'Inventory';
    }

    public function permission(): string
    {
        return 'stock_count.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Counted';
    }

    public function choiceLabel(): string
    {
        return 'Lines';
    }

    public function choices(): array
    {
        return ['differing' => 'Only lines with a difference', 'posted' => 'Only counts posted to stock', 'shortages' => 'Only shortages'];
    }

    public function note(): string
    {
        return 'Quantities are in each item\'s base unit. Values are estimates at the line\'s cost when its book figure was taken; a shortage is posted at the stock\'s average cost on the day it is posted (see the stock ledger for what was posted). '
            .'Blind counts still being counted and cancelled counts are left out.';
    }

    public function columns(): array
    {
        return [
            new C('count_number', 'Count'), new C('count_date', 'Date', C::DATE), new C('branch', 'Branch'), new C('item_code', 'Code'), new C('item_name', 'Item'), new C('batch_no', 'Batch'),
            new C('book_text', 'Books'), new C('counted_text', 'Counted'), new C('difference_text', 'Difference'), new C('unit_cost', 'Cost per unit (₹)', C::MONEY),
            new C('variance_value', 'Value (₹)', C::MONEY), new C('standing', 'Stands'),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        $query = StockCountLine::query()
            ->join('stock_counts as c', 'c.id', '=', 'stock_count_lines.stock_count_id')
            ->leftJoin('locations as l', 'l.id', '=', 'stock_count_lines.location_id')
            ->whereNull('c.deleted_at')->where('c.state', 'open')
            ->where(fn (Builder $q) => $q->where('c.blind', false)->orWhere('c.stage', 'review'))
            ->whereNotNull('stock_count_lines.counted_quantity')
            ->select(['stock_count_lines.id', 'stock_count_lines.item_code', 'stock_count_lines.item_name', 'stock_count_lines.batch_no', 'stock_count_lines.book_quantity',
                'stock_count_lines.counted_quantity', 'stock_count_lines.unit_cost', 'c.count_number', 'c.count_date', 'c.stage', 'c.approval_status as count_approval', 'c.posted_at', 'l.name as branch'])
            ->selectRaw(StockCountFigures::DIFFERENCE_SQL.' as difference')
            ->selectRaw(StockCountFigures::VALUE_SQL.' as variance_value');

        $this->between($query, 'c.count_date', $input);
        $input->branch === null || $query->where('stock_count_lines.location_id', $input->branch);

        match ($input->choice) {
            'differing' => $query->whereColumn('stock_count_lines.counted_quantity', '<>', 'stock_count_lines.book_quantity'),
            'shortages' => $query->whereColumn('stock_count_lines.counted_quantity', '<', 'stock_count_lines.book_quantity'),
            'posted' => $query->whereNotNull('c.posted_at'),
            default => null,
        };

        return $query->orderByDesc('c.count_date')->orderByDesc('c.id')->orderBy('stock_count_lines.item_name')->orderBy('stock_count_lines.id');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);
        $trim = fn (mixed $v) => $v === null ? '' : (rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.') ?: '0');
        $difference = $row->getAttribute('difference');

        $out['book_text'] = $trim($row->getAttribute('book_quantity'));
        $out['counted_text'] = $trim($row->getAttribute('counted_quantity'));
        $out['difference_text'] = $difference === null ? '' : ((float) $difference > 0 ? '+' : '').$trim($difference);
        $out['standing'] = match (true) {
            $row->getAttribute('posted_at') !== null => 'Posted',
            (string) $row->getAttribute('count_approval') === 'approved' => 'Approved, not posted',
            (string) $row->getAttribute('count_approval') === 'pending' => 'Waiting for approval',
            (string) $row->getAttribute('stage') === 'review' => 'In review',
            default => 'Counting',
        };

        return $out;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $value = StockCountFigures::VALUE_SQL;
        $t = $this->totals($this->query($input, $user), 'count(*) as total, coalesce(sum(stock_count_lines.counted_quantity <> stock_count_lines.book_quantity), 0) as differing, '
            .'coalesce(sum(case when '.$value.' < 0 then -'.$value.' else 0 end), 0) as shortage, coalesce(sum(case when '.$value.' > 0 then '.$value.' else 0 end), 0) as excess');

        $total = (int) ($t->total ?? 0);
        $differing = (int) ($t->differing ?? 0);

        return [
            'Lines counted' => number_format($total),
            'With a difference' => number_format($differing),
            'Lines that matched' => $total === 0 ? '—' : number_format(($total - $differing) * 100 / $total, 1).' %',
            'Short (estimate, ₹)' => number_format((float) ($t->shortage ?? 0), 2),
            'Found over (estimate, ₹)' => number_format((float) ($t->excess ?? 0), 2),
        ];
    }
}
