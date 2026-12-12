<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Procurement\Models\Grn;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * What was lost as scrap, by where it was lost, the item, the branch and the reason given: stock scrapped from the shelf (the stock ledger), units rejected on the shop floor (production output) and goods
 * rejected on arrival (goods receipts). The three never overlap — a rejected unit never reaches stock, so it is not also a scrap entry.
 */
final class ScrapAnalysis extends Report
{
    private const ORIGINS = ['stock' => 'Scrapped from stock', 'production' => 'Rejected in production', 'supplier' => 'Rejected on receipt'];

    public function key(): string
    {
        return 'scrap-analysis';
    }

    public function title(): string
    {
        return 'Scrap analysis';
    }

    public function description(): string
    {
        return 'Scrap and rejects by origin (stock scrapped, rejected in production, rejected on receipt from a supplier), item, branch and the reason recorded, with quantity and value.';
    }

    public function group(): string
    {
        return 'Production';
    }

    public function permission(): string
    {
        return 'stock.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Scrapped between';
    }

    public function choiceLabel(): string
    {
        return 'Origin';
    }

    public function choices(): array
    {
        return self::ORIGINS;
    }

    public function note(): string
    {
        return 'Quantities are in each item’s base unit. Scrapped stock is valued at what the stock was carried at; a production reject at the material cost of a good unit when it was reported; a rejection on receipt at the order’s cost. Reasons are grouped as typed (ignoring capital letters and spaces).';
    }

    public function columns(): array
    {
        return [
            new C('origin_label', 'Origin'), new C('item_code', 'Code'), new C('item_name', 'Item'), new C('branch', 'Branch'), new C('reason', 'Reason'),
            new C('entries', 'Entries', C::NUMBER), new C('quantity', 'Quantity'), new C('unit', 'Unit'), new C('value', 'Value', C::MONEY),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $origins = $input->choice !== null && $input->choice !== '' ? [$input->choice] : array_keys(self::ORIGINS);
        $rows = [];

        foreach ($origins as $origin) {
            $query = match ($origin) {
                'stock' => $this->stock($input),
                'production' => $this->production($input),
                default => $this->supplier($input),
            };

            foreach ($query->get() as $r) {
                $rows[] = [
                    'origin' => $origin, 'origin_label' => self::ORIGINS[$origin], 'item_code' => $r->getAttribute('item_code'), 'item_name' => $r->getAttribute('item_name'), 'branch' => $r->getAttribute('branch'),
                    'reason' => trim((string) $r->getAttribute('reason')) === '' ? 'No reason given' : trim((string) $r->getAttribute('reason')),
                    'entries' => (int) $r->getAttribute('entries'), 'quantity' => $this->plain($r->getAttribute('quantity')), 'unit' => $r->getAttribute('unit'), 'value' => bcadd((string) $r->getAttribute('value'), '0', 2),
                ];
            }
        }

        usort($rows, fn (array $a, array $b): int => [-(float) $a['value'], $a['item_name'], $a['origin'], $a['branch'], $a['reason']] <=> [-(float) $b['value'], $b['item_name'], $b['origin'], $b['branch'], $b['reason']]);

        return collect($rows)->map(fn (array $r): stdClass => $this->asRow($r))->values();
    }

    /** @return Builder<StockMovement> */
    private function stock(ReportInput $input): Builder
    {
        $query = StockMovement::query()->where('stock_movements.movement_type', StockMovement::SCRAP)
            ->join('items as it', 'it.id', '=', 'stock_movements.item_id')->join('units as u', 'u.id', '=', 'it.base_unit_id')->join('locations as l', 'l.id', '=', 'stock_movements.location_id')
            ->groupBy('stock_movements.item_id', 'stock_movements.location_id', 'it.code', 'it.name', 'u.code', 'l.name')->groupByRaw("lower(trim(coalesce(stock_movements.reason, '')))")
            ->selectRaw('it.code as item_code, it.name as item_name, u.code as unit, l.name as branch, min(stock_movements.reason) as reason, count(*) as entries, -sum(stock_movements.quantity) as quantity, -sum(stock_movements.value) as value');

        $this->between($query, 'stock_movements.moved_at', $input, true);
        $input->branch === null || $query->where('stock_movements.location_id', $input->branch);

        return $query;
    }

    /** @return Builder<ProductionOrder> */
    private function production(ReportInput $input): Builder
    {
        $query = ProductionOrder::query()->join('production_outputs as o', 'o.production_order_id', '=', 'production_orders.id')->where('o.rejected_quantity', '>', 0)
            ->join('items as it', 'it.id', '=', 'production_orders.item_id')->join('units as u', 'u.id', '=', 'it.base_unit_id')->join('locations as l', 'l.id', '=', 'production_orders.location_id')
            ->groupBy('production_orders.item_id', 'production_orders.location_id', 'it.code', 'it.name', 'u.code', 'l.name')->groupByRaw("lower(trim(coalesce(o.reject_reason, '')))")
            ->selectRaw('it.code as item_code, it.name as item_name, u.code as unit, l.name as branch, min(o.reject_reason) as reason, count(*) as entries, sum(o.rejected_quantity) as quantity, sum(o.rejected_quantity * o.unit_cost) as value');

        $this->between($query, 'o.recorded_at', $input, true);
        $input->branch === null || $query->where('production_orders.location_id', $input->branch);

        return $query;
    }

    /** @return Builder<Grn> */
    private function supplier(ReportInput $input): Builder
    {
        $query = Grn::query()->join('grn_items as gi', 'gi.grn_id', '=', 'grns.id')->where('grns.approval_status', 'approved')->whereNull('gi.deleted_at')->whereColumn('gi.base_received', '>', 'gi.base_accepted')
            ->join('items as it', 'it.id', '=', 'gi.item_id')->join('units as u', 'u.id', '=', 'it.base_unit_id')->join('locations as l', 'l.id', '=', 'grns.location_id')
            ->groupBy('gi.item_id', 'grns.location_id', 'it.code', 'it.name', 'u.code', 'l.name')->groupByRaw("lower(trim(coalesce(gi.reject_reason, '')))")
            ->selectRaw('it.code as item_code, it.name as item_name, u.code as unit, l.name as branch, min(gi.reject_reason) as reason, count(*) as entries, sum(gi.base_received - gi.base_accepted) as quantity, sum((gi.base_received - gi.base_accepted) * gi.unit_cost) as value');

        $this->between($query, 'grns.grn_date', $input);
        $input->branch === null || $query->where('grns.location_id', $input->branch);

        return $query;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->collection($input, $user);
        $out = [];

        foreach (self::ORIGINS as $origin => $label) {
            $sum = $rows->where('origin', $origin)->reduce(fn (string $c, stdClass $r): string => bcadd($c, (string) $r->value, 2), '0.00');

            if ($input->choice === null || $input->choice === '' || $input->choice === $origin) {
                $out[$label.' (₹)'] = number_format((float) $sum, 2);
            }
        }

        $out['Total (₹)'] = number_format((float) $rows->reduce(fn (string $c, stdClass $r): string => bcadd($c, (string) $r->value, 2), '0.00'), 2);

        return $out;
    }
}
