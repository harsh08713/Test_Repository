<?php

namespace App\Modules\Production\Services;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Services\CostResolver;
use App\Modules\Procurement\Services\ReorderSuggestions;
use App\Modules\Production\Models\Bom;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Material requirements planning: **what must be bought or made so that the open production orders can run** — and it only *proposes*. Nothing is ordered, reserved or planned for anyone.
 *
 * Demand is what the open production orders (draft, released, in progress) still need of each component — the quantity the order copied from its bill less what has been issued — and,
 * optionally, a "what if we make…" quantity of a finished item that is worked down through its bill. Supply, for each item at each branch, is the stock on hand that can be used (an expired
 * or quarantined batch cannot), what is still due from suppliers on approved orders (`ReorderSuggestions::dueOnOrders()`, the one place that is worked out) and what open production orders
 * will still make of it. **shortage = required − usable stock − due on orders − still to be made**, never below zero.
 *
 * Multi-level: an item that has an approved, active bill of its own and is short is *made*, so what it takes (`BomService::requirements()`, wastage included) becomes demand for its components
 * in turn, down to raw materials. Everything at a branch is looked at against that branch's stock only. It is **not time-phased**: it compares the whole requirement with everything on hand and due,
 * and tells you the date to order by (the earliest start date less the supplier's lead time) — it does not forecast when stock will run out.
 *
 * It sees only the branches the signed-in person works in (the models' scopes), and every figure is in the item's base unit, 3 decimals, with bcmath.
 */
final class MaterialPlanner
{
    /** Orders that still need material. */
    public const OPEN_STATES = ['draft', 'released', 'in_progress'];

    /** How many passes down the bills are made before the answer is taken as it stands (a bill goes down at most `BomService::MAX_DEPTH` levels). */
    private const PASSES = BomService::MAX_DEPTH + 2;

    public function __construct(
        private readonly BomService $boms,
        private readonly ReorderSuggestions $suppliers,
        private readonly CostResolver $costs,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  list<int>|null  $orderIds  plan for these production orders only (null = every open one)
     * @param  list<array{item_id: int, quantity: string, location_id: int}>  $whatIf  finished items to make in addition, and where
     * @param  int|null  $locationId  one branch only (it must be one the person works in)
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     orders: list<array{id: int, number: string, item_name: string, planned: string, starts: string, state: string, branch: string, short_items: int}>,
     *     short: int, estimate: string, estimate_missing: int
     * }
     */
    public function plan(?array $orderIds = null, array $whatIf = [], ?int $locationId = null, ?CarbonInterface $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $company = (int) $this->tenant->activeCompanyId();

        $branches = array_map('intval', Location::query()->pluck('id')->all());   // only the branches this person works in

        if ($locationId !== null) {
            $branches = in_array($locationId, $branches, true) ? [$locationId] : [];
        }

        if ($branches === []) {
            return ['rows' => [], 'orders' => [], 'short' => 0, 'estimate' => '0.00', 'estimate_missing' => 0];
        }

        $orders = ProductionOrder::query()->whereIn('state', self::OPEN_STATES)->whereIn('location_id', $branches)
            ->when($orderIds !== null, fn ($q) => $q->whereKey($orderIds))
            ->with('components')->orderBy('planned_start')->orderBy('id')->get();

        // ---- demand --------------------------------------------------------------------------------------------------------------------
        $issued = $orders->isEmpty() ? collect() : DB::table('production_issues')->whereIn('production_order_id', $orders->pluck('id')->all())
            ->groupBy('production_component_id')->selectRaw('production_component_id as id, sum(quantity) as quantity')->pluck('quantity', 'id');

        /** @var array<int, array<int, array{qty: string, needed_by: string|null, sources: array<string, string>}>> $base item => branch => demand */
        $base = [];

        foreach ($orders as $order) {
            foreach ($order->components as $component) {
                $left = bcsub((string) $component->required_quantity, (string) ($issued[$component->id] ?? '0'), 3);

                if (bccomp($left, '0', 3) > 0) {
                    $this->add($base, (int) $component->item_id, (int) $order->location_id, $left, $order->planned_start->toDateString(), $order->order_number);
                }
            }
        }

        foreach ($whatIf as $line) {
            if (in_array((int) $line['location_id'], $branches, true) && bccomp($line['quantity'], '0', 3) > 0) {
                $this->add($base, (int) $line['item_id'], (int) $line['location_id'], bcadd($line['quantity'], '0', 3), null, 'What if');
            }
        }

        // ---- supply --------------------------------------------------------------------------------------------------------------------
        $stock = [];

        foreach (StockBalance::query()->leftJoin('batches as b', 'b.id', '=', 'stock_balances.batch_id')
            ->whereIn('stock_balances.location_id', $branches)->where('stock_balances.quantity', '>', 0)
            ->groupBy('stock_balances.item_id', 'stock_balances.location_id')
            ->selectRaw('stock_balances.item_id, stock_balances.location_id, sum(stock_balances.quantity) as total, sum(case when stock_balances.batch_id is null or (b.status = ? and (b.expiry_date is null or b.expiry_date >= ?)) then stock_balances.quantity else 0 end) as usable', ['active', $today->toDateString()])
            ->get() as $row) {
            $stock[(int) $row->item_id][(int) $row->location_id] = ['total' => bcadd((string) $row->getAttribute('total'), '0', 3), 'usable' => bcadd((string) $row->getAttribute('usable'), '0', 3)];
        }

        $due = $this->suppliers->dueOnOrders($company, $branches);
        $making = $this->stillToMake($branches);

        $supply = fn (int $item, int $branch): array => [
            'usable' => $stock[$item][$branch]['usable'] ?? '0.000',
            'held' => bcsub($stock[$item][$branch]['total'] ?? '0.000', $stock[$item][$branch]['usable'] ?? '0.000', 3),
            'due' => $due[$item][$branch]['quantity'] ?? '0.000',
            'making' => $making[$item][$branch] ?? '0.000',
        ];
        $shortage = function (string $gross, array $s): string {
            $left = bcsub($gross, bcadd($s['usable'], bcadd($s['due'], $s['making'], 3), 3), 3);

            return bccomp($left, '0', 3) > 0 ? $left : '0.000';
        };

        // ---- work down the bills -------------------------------------------------------------------------------------------------------
        /** @var array<int, Bom> $bills the latest approved, active bill that makes each item */
        $bills = [];

        foreach (Bom::query()->usable()->orderBy('id')->get() as $bom) {
            $bills[(int) $bom->item_id] = $bom;
        }

        $madeNames = $bills === [] ? [] : Item::query()->whereIn('id', array_keys($bills))->pluck('name', 'id')->all();
        $memo = [];
        $gross = $base;

        for ($pass = 0; $pass < self::PASSES; $pass++) {
            $next = $base;

            foreach ($gross as $item => $byBranch) {
                if (! isset($bills[$item])) {
                    continue;
                }

                foreach ($byBranch as $branch => $demand) {
                    $net = $shortage($demand['qty'], $supply($item, $branch));

                    if (bccomp($net, '0', 3) <= 0) {
                        continue;
                    }

                    $needs = $memo[$bills[$item]->getKey().'|'.$net] ??= $this->boms->requirements($bills[$item], $net);

                    foreach ($needs as $component => $quantity) {
                        $this->add($next, $component, $branch, $quantity, $demand['needed_by'], 'To make '.($madeNames[$item] ?? 'a sub-assembly'));
                    }
                }
            }

            $settled = $this->quantities($next) === $this->quantities($gross);
            $gross = $next;

            if ($settled) {
                break;
            }
        }

        // ---- rows ----------------------------------------------------------------------------------------------------------------------
        $itemIds = array_keys($gross);
        $items = $itemIds === [] ? collect() : Item::query()->with('baseUnit:id,code')->whereIn('id', $itemIds)->get()->keyBy('id');
        $places = Location::query()->whereIn('id', $branches)->pluck('name', 'id');
        $lastSupplier = [];
        $rows = [];
        $estimate = '0.00';
        $missing = 0;

        foreach ($gross as $itemId => $byBranch) {
            $item = $items[$itemId] ?? null;

            if ($item === null) {
                continue;   // an item that is no longer there cannot be planned
            }

            foreach ($byBranch as $branch => $demand) {
                $s = $supply($itemId, $branch);
                $short = $shortage($demand['qty'], $s);
                $make = isset($bills[$itemId]);
                $supplier = null;
                $lead = null;

                if (! $make && bccomp($short, '0', 3) > 0) {
                    $supplier = $lastSupplier[$itemId] ??= ($this->suppliers->supplierFor($company, $itemId) ?? false);
                    $lead = $supplier === false ? null : $supplier->lead_time_days;
                }

                $needBy = $demand['needed_by'];
                $orderBy = $needBy !== null && $lead !== null ? date('Y-m-d', strtotime($needBy.' -'.(int) $lead.' days')) : null;
                $unitCost = null;
                $value = null;

                if (! $make && bccomp($short, '0', 3) > 0 && $item->baseUnit !== null) {
                    $unitCost = $this->costs->unitCost($item, $item->baseUnit, $branch)['unit_cost'] ?? null;
                    $value = $unitCost === null ? null : bcadd(bcmul($short, $unitCost, 6), '0.005', 2);

                    if ($value === null) {
                        $missing++;   // no cost to estimate from: said so, never counted as zero
                    } else {
                        $estimate = bcadd($estimate, $value, 2);
                    }
                }

                $rows[] = [
                    'item_id' => $itemId, 'item_code' => $item->code, 'item_name' => $item->name, 'unit' => $item->baseUnit?->code,
                    'location_id' => $branch, 'location_name' => (string) ($places[$branch] ?? ''),
                    'required' => $demand['qty'], 'on_hand' => $s['usable'], 'held' => $s['held'], 'on_order' => $s['due'], 'in_production' => $s['making'], 'shortage' => $short,
                    'action' => bccomp($short, '0', 3) <= 0 ? 'covered' : ($make ? 'make' : 'buy'),
                    'needed_by' => $needBy,
                    'order_by' => $orderBy, 'order_late' => $orderBy !== null && $orderBy < $today->toDateString(),
                    'arrives_late' => bccomp($short, '0', 3) > 0 && bccomp($s['due'], '0', 3) > 0 && $needBy !== null && ($due[$itemId][$branch]['last_expected'] ?? null) !== null && $due[$itemId][$branch]['last_expected'] > $needBy,
                    'supplier_id' => $supplier === null || $supplier === false ? null : $supplier->id, 'supplier_name' => $supplier === null || $supplier === false ? null : $supplier->name, 'lead_time_days' => $lead,
                    'unit_cost' => $unitCost, 'value' => $value,
                    'needed_for' => $this->sources($demand['sources']),
                ];
            }
        }

        usort($rows, fn (array $a, array $b): int => [bccomp($b['shortage'], '0', 3), $a['needed_by'] ?? '9999-99-99', $a['item_name'], $a['location_id']]
            <=> [bccomp($a['shortage'], '0', 3), $b['needed_by'] ?? '9999-99-99', $b['item_name'], $b['location_id']]);

        $short = array_values(array_filter($rows, fn (array $r): bool => $r['action'] !== 'covered'));
        $shortKeys = [];

        foreach ($short as $r) {
            $shortKeys[$r['item_id'].'|'.$r['location_id']] = true;
        }

        $summary = [];

        foreach ($orders as $order) {
            $summary[] = [
                'id' => (int) $order->id, 'number' => $order->order_number, 'item_name' => $order->item_name, 'planned' => bcadd((string) $order->planned_quantity, '0', 3),
                'starts' => $order->planned_start->toDateString(), 'state' => $order->state, 'branch' => (string) ($places[$order->location_id] ?? ''),
                'short_items' => count(array_filter($order->components->all(), fn ($c): bool => isset($shortKeys[$c->item_id.'|'.$order->location_id]))),
            ];
        }

        return ['rows' => $rows, 'orders' => $summary, 'short' => count($short), 'estimate' => $estimate, 'estimate_missing' => $missing];
    }

    /**
     * What open production orders will still make of each item at each branch: planned less the good output reported so far, never below zero.
     * The plan nets it as supply; the production dashboard shows it beside upcoming deliveries.
     *
     * @param  list<int>  $branches
     * @return array<int, array<int, string>> item => branch => quantity
     */
    public function stillToMake(array $branches): array
    {
        $open = ProductionOrder::query()->whereIn('state', self::OPEN_STATES)->whereIn('location_id', $branches)->get(['id', 'item_id', 'location_id', 'planned_quantity']);
        $good = $open->isEmpty() ? collect() : DB::table('production_outputs')->whereIn('production_order_id', $open->pluck('id')->all())
            ->groupBy('production_order_id')->selectRaw('production_order_id as id, sum(good_quantity) as quantity')->pluck('quantity', 'id');
        $out = [];

        foreach ($open as $order) {
            $left = bcsub((string) $order->planned_quantity, (string) ($good[$order->id] ?? '0'), 3);

            if (bccomp($left, '0', 3) > 0) {
                $out[(int) $order->item_id][(int) $order->location_id] = bcadd($out[(int) $order->item_id][(int) $order->location_id] ?? '0', $left, 3);
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array<int, array{qty: string, needed_by: string|null, sources: array<string, string>}>>  $map
     */
    private function add(array &$map, int $item, int $branch, string $quantity, ?string $neededBy, string $label): void
    {
        $was = $map[$item][$branch] ?? ['qty' => '0.000', 'needed_by' => null, 'sources' => []];
        $was['qty'] = bcadd($was['qty'], $quantity, 3);
        $was['needed_by'] = $neededBy !== null && ($was['needed_by'] === null || $neededBy < $was['needed_by']) ? $neededBy : $was['needed_by'];
        $was['sources'][$label] = bcadd($was['sources'][$label] ?? '0', $quantity, 3);
        $map[$item][$branch] = $was;
    }

    /**
     * @param  array<int, array<int, array{qty: string, needed_by: string|null, sources: array<string, string>}>>  $map
     * @return array<string, string>
     */
    private function quantities(array $map): array
    {
        $out = [];

        foreach ($map as $item => $byBranch) {
            foreach ($byBranch as $branch => $demand) {
                $out[$item.'|'.$branch] = $demand['qty'];
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * What an item is needed for, as one line of text: the orders (and sub-assemblies) with their quantities, the first few and a count of the rest.
     *
     * @param  array<string, string>  $sources
     */
    private function sources(array $sources): string
    {
        $parts = [];

        foreach ($sources as $label => $quantity) {
            $parts[] = $label.' ('.(rtrim(rtrim($quantity, '0'), '.') ?: '0').')';
        }

        return count($parts) <= 4 ? implode(', ', $parts) : implode(', ', array_slice($parts, 0, 4)).' and '.(count($parts) - 4).' more';
    }
}
