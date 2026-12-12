<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Eloquent\Builder;

/**
 * For each item at each branch: what it held when the period began, what came in and went out and by which kind of movement, and what it held at the end — summed straight from the stock ledger,
 * so opening + received + found + transferred in − issued − scrapped − lost − transferred out = closing, always.
 */
final class StockMovementAnalysis extends Report
{
    /** @var array<string, string> column => the ledger kinds it adds up (a movement's quantity is signed: in is +, out is −) */
    private const KINDS = [
        'received' => StockMovement::RECEIPT, 'found' => StockMovement::ADJUSTMENT_IN, 'transferred_in' => StockMovement::TRANSFER_IN,
        'issued' => StockMovement::ISSUE, 'purchase_returned' => StockMovement::PURCHASE_RETURN, 'scrapped' => StockMovement::SCRAP, 'lost' => StockMovement::ADJUSTMENT_OUT, 'transferred_out' => StockMovement::TRANSFER_OUT,
    ];

    public function key(): string
    {
        return 'stock-movement-analysis';
    }

    public function title(): string
    {
        return 'Stock movement analysis';
    }

    public function description(): string
    {
        return 'By item and branch: opening stock, what was received, found, transferred in, issued, returned to suppliers, scrapped, lost and transferred out in the period, and the closing stock.';
    }

    public function group(): string
    {
        return 'Inventory';
    }

    public function permission(): string
    {
        return 'stock.view';
    }

    public function filters(): array
    {
        return ['date', 'branch'];
    }

    public function dateLabel(): string
    {
        return 'Moved between';
    }

    public function note(): string
    {
        return 'Read from the stock ledger in each item’s base unit. Outgoing kinds are shown as positive quantities. Opening is the stock at the start of the first day; closing is the stock at the end of the last day. An item with no stock and no movement is not listed.';
    }

    public function columns(): array
    {
        return [
            new C('item_code', 'Code'), new C('item_name', 'Item'), new C('branch', 'Branch'), new C('unit', 'Unit'), new C('opening', 'Opening'), new C('received', 'Received'), new C('found', 'Found'),
            new C('transferred_in', 'Transferred in'), new C('issued', 'Issued'), new C('purchase_returned', 'Returned to supplier'), new C('scrapped', 'Scrapped'), new C('lost', 'Lost'),
            new C('transferred_out', 'Transferred out'), new C('closing', 'Closing'),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        $from = ($input->from ?? now()->startOfMonth()->toDateString()).' 00:00:00';
        $to = ($input->to ?? now()->toDateString()).' 23:59:59';

        $query = StockMovement::query()
            ->join('items as it', 'it.id', '=', 'stock_movements.item_id')->join('units as u', 'u.id', '=', 'it.base_unit_id')->join('locations as l', 'l.id', '=', 'stock_movements.location_id')
            ->groupBy('stock_movements.item_id', 'stock_movements.location_id', 'it.code', 'it.name', 'u.code', 'l.name')
            ->select(['stock_movements.item_id', 'stock_movements.location_id', 'it.code as item_code', 'it.name as item_name', 'u.code as unit', 'l.name as branch'])
            ->selectRaw('sum(case when stock_movements.moved_at < ? then stock_movements.quantity else 0 end) as opening', [$from]);

        foreach (self::KINDS as $column => $kind) {
            $sign = in_array($kind, [StockMovement::RECEIPT, StockMovement::ADJUSTMENT_IN, StockMovement::TRANSFER_IN], true) ? '' : '-';
            $query->selectRaw("{$sign}sum(case when stock_movements.movement_type = ? and stock_movements.moved_at between ? and ? then stock_movements.quantity else 0 end) as {$column}", [$kind, $from, $to]);
        }

        $query->selectRaw('sum(case when stock_movements.moved_at <= ? then stock_movements.quantity else 0 end) as closing', [$to])
            ->havingRaw('opening <> 0 or closing <> 0 or sum(case when stock_movements.moved_at between ? and ? then 1 else 0 end) > 0', [$from, $to]);

        $input->branch === null || $query->where('stock_movements.location_id', $input->branch);

        return $query->orderBy('it.name')->orderBy('stock_movements.item_id')->orderBy('stock_movements.location_id');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);

        foreach (['opening', 'closing', ...array_keys(self::KINDS)] as $column) {
            $out[$column] = $this->plain($row->{$column} ?? null);
        }

        return $out;
    }
}
