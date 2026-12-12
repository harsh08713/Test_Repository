<?php

namespace App\Modules\Production\Services;

use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Services\CostResolver;
use App\Modules\Production\Models\Bom;

/**
 * The material cost sheet of a bill of materials: what it costs to make its output, component by component, with a component that has a bill of its own (the latest approved, active one) *rolled up*
 * from that bill instead of taken as a purchased item — down to raw materials, as many levels as `BomService::MAX_DEPTH`.
 *
 * A raw material is costed by `CostResolver` — the company's costing method (moving average, else the item's standard cost), at one branch's stock when a branch is given and the company's otherwise — and an
 * item with **no cost** is left out of the total and counted as *missing*; it is never taken as zero, so the total says it is incomplete rather than quietly understating. Quantities are what
 * `BomService::requirements()` says (wastage included). Labour and overhead are not on a bill, so they are **not** in this cost; it is a material cost sheet. It writes nothing.
 */
final class BomCosting
{
    public function __construct(private readonly BomService $boms, private readonly CostResolver $costs) {}

    /**
     * @return array{
     *     lines: list<array{depth: int, item_id: int, item_code: string|null, item_name: string, unit: string|null, quantity: string, unit_cost: string|null, amount: string|null, source: string, made: bool, complete: bool}>,
     *     output: string, total: string, missing: int, complete: bool, per_unit: string|null, standard_cost: string|null, variance_percent: string|null
     * }
     */
    public function sheet(Bom $bom, ?int $locationId = null): array
    {
        $lines = [];
        $missing = 0;
        $output = bcadd((string) $bom->output_quantity, '0', 3);
        $total = $this->roll($bom, $output, 0, [(int) $bom->item_id], $locationId, $lines, $missing);

        $perUnit = bccomp($output, '0', 3) > 0 ? bcadd(bcdiv($total, $output, 8), '0.00005', 4) : null;
        $finished = Item::query()->find($bom->item_id, ['id', 'standard_cost']);
        $standard = $finished?->standard_cost === null ? null : bcadd((string) $finished->standard_cost, '0', 4);
        $variance = $perUnit !== null && $standard !== null && bccomp($standard, '0', 4) > 0 && $missing === 0
            ? bcadd(bcdiv(bcmul(bcsub($perUnit, $standard, 6), '100', 6), $standard, 6), bccomp($perUnit, $standard, 6) >= 0 ? '0.05' : '-0.05', 1)
            : null;

        return ['lines' => $lines, 'output' => $output, 'total' => $total, 'missing' => $missing, 'complete' => $missing === 0, 'per_unit' => $perUnit, 'standard_cost' => $standard, 'variance_percent' => $variance];
    }

    /**
     * Cost what $quantity of the bill's finished item takes: one line per component (a sub-assembly is followed by its own lines, one level deeper). Returns the total of what could be costed.
     *
     * @param  numeric-string  $quantity
     * @param  list<int>  $path  the items above (a loop is cut here)
     * @param  list<array<string, mixed>>  $lines
     */
    private function roll(Bom $bom, string $quantity, int $depth, array $path, ?int $locationId, array &$lines, int &$missing): string
    {
        $needs = $this->boms->requirements($bom, $quantity);
        $items = Item::query()->with('baseUnit:id,code')->whereIn('id', array_keys($needs))->get()->keyBy('id');
        $total = '0.00';

        foreach ($needs as $itemId => $needed) {
            $item = $items[$itemId] ?? null;

            if ($item === null) {
                continue;
            }

            $sub = $depth < BomService::MAX_DEPTH && ! in_array($itemId, $path, true) ? $this->boms->usableFor($itemId) : null;
            $at = count($lines);
            $lines[] = ['depth' => $depth, 'item_id' => $itemId, 'item_code' => $item->code, 'item_name' => $item->name, 'unit' => $item->baseUnit?->code, 'quantity' => $needed,
                'unit_cost' => null, 'amount' => null, 'source' => 'none', 'made' => $sub !== null, 'complete' => true];

            if ($sub !== null) {
                $before = $missing;
                $amount = $this->roll($sub, $needed, $depth + 1, [...$path, $itemId], $locationId, $lines, $missing);
                $lines[$at]['amount'] = $amount;
                $lines[$at]['unit_cost'] = bccomp($needed, '0', 3) > 0 ? bcadd(bcdiv($amount, $needed, 8), '0.00005', 4) : null;
                $lines[$at]['source'] = 'bill';
                $lines[$at]['complete'] = $missing === $before;
                $total = bcadd($total, $amount, 2);

                continue;
            }

            $cost = $item->baseUnit === null ? null : $this->costs->unitCost($item, $item->baseUnit, $locationId);

            if ($cost === null) {
                $missing++;
                $lines[$at]['complete'] = false;

                continue;
            }

            $amount = bcadd(bcmul($needed, $cost['unit_cost'], 6), '0.005', 2);
            $lines[$at]['unit_cost'] = $cost['unit_cost'];
            $lines[$at]['amount'] = $amount;
            $lines[$at]['source'] = $cost['source'];
            $total = bcadd($total, $amount, 2);
        }

        return $total;
    }
}
