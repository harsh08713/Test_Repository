<?php

namespace App\Modules\Production\Services;

use App\Models\User;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\StockQuery;
use App\Modules\Masters\Exceptions\UomException;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Services\UomConverter;
use App\Modules\Production\Models\Bom;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\SalesOrderAccess;
use App\Modules\Shared\Models\Location;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The production dashboard: open and late orders, what was completed and reported in a period, orders by state and by month, yield by item, the late orders themselves and
 * the deliveries coming up for items the company makes. Read-only. "Late" is only `ProductionOrder::scopeLate`; what open orders will still make is only
 * `MaterialPlanner::stillToMake`; the material value is what the stock ledger says was issued to production orders. Yield is worked out **per item** (good ÷ good + rejected):
 * quantities of different items are never added together.
 */
final class ProductionDashboard
{
    public const TREND_MONTHS = 6;

    /** How far ahead upcoming deliveries are looked for. */
    public const DELIVERY_DAYS = 30;

    public function __construct(
        private readonly MaterialPlanner $planner,
        private readonly StockQuery $stock,
        private readonly SalesOrderAccess $salesOrders,
        private readonly UomConverter $uom,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $user, CarbonImmutable $from, CarbonImmutable $to, ?int $locationId = null, ?CarbonInterface $today = null): array
    {
        $today = CarbonImmutable::instance(($today ?? now())->copy()->startOfDay());
        $orders = fn (): Builder => ProductionOrder::query()->when($locationId !== null, fn (Builder $q) => $q->where('production_orders.location_id', $locationId));
        $start = $from->startOfDay();
        $end = $to->endOfDay();

        $outputs = DB::table('production_outputs as o')->whereIn('o.production_order_id', $orders()->select('production_orders.id'))->whereBetween('o.recorded_at', [$start, $end]);

        $byState = $orders()->toBase()->groupBy('state')->selectRaw('state, count(*) as n')->pluck('n', 'state');
        $states = [];

        foreach (ProductionOrder::STATES as $key => $label) {
            $states[] = ['key' => $key, 'label' => $label, 'value' => (int) ($byState[$key] ?? 0)];
        }

        return [
            'cards' => [
                'open' => $orders()->whereIn('state', MaterialPlanner::OPEN_STATES)->count(),
                'late' => $orders()->late($today)->count(),
                'completed' => $orders()->where('state', 'completed')->whereBetween('completed_at', [$start, $end])->count(),
                'reports' => (clone $outputs)->count(),
                'with_rejects' => (clone $outputs)->where('o.rejected_quantity', '>', 0)->distinct()->count('o.production_order_id'),
                'material_value' => bcadd(ltrim((string) StockMovement::query()->where('source_type', 'production_issue')->where('movement_type', StockMovement::ISSUE)
                    ->whereBetween('moved_at', [$start, $end])->when($locationId !== null, fn ($q) => $q->where('location_id', $locationId))->sum('value'), '-'), '0', 2),
            ],
            'states' => $states,
            'trend' => $this->trend($orders, $to),
            'yields' => $this->yields(clone $outputs),
            'late' => $this->lateOrders($orders, $today),
            'deliveries' => $user->can('sales_order.view') ? $this->deliveries($user, $locationId, $today) : null,
        ];
    }

    /**
     * Orders released and orders completed in each of the `TREND_MONTHS` months up to the end of the period.
     *
     * @param  \Closure(): Builder<ProductionOrder>  $orders
     * @return array{labels: list<string>, released: list<int>, completed: list<int>}
     */
    private function trend(\Closure $orders, CarbonImmutable $to): array
    {
        $first = $to->startOfMonth()->subMonthsNoOverflow(self::TREND_MONTHS - 1);
        $last = $to->endOfMonth();
        $count = fn (string $column) => $orders()->whereBetween($column, [$first->startOfDay(), $last->endOfDay()])->toBase()
            ->groupByRaw("date_format({$column}, '%Y-%m')")->selectRaw("date_format({$column}, '%Y-%m') as month, count(*) as n")->pluck('n', 'month');

        $released = $count('released_at');
        $completed = $count('completed_at');
        $out = ['labels' => [], 'released' => [], 'completed' => []];

        for ($month = $first; $month->lte($last); $month = $month->addMonthNoOverflow()) {
            $key = $month->format('Y-m');
            $out['labels'][] = $month->format('M Y');
            $out['released'][] = (int) ($released[$key] ?? 0);
            $out['completed'][] = (int) ($completed[$key] ?? 0);
        }

        return $out;
    }

    /**
     * Good and rejected output reported in the period, per item (never added across items), the most made first.
     *
     * @return list<array{item_id: int, item: string, unit: string|null, good: string, rejected: string, yield: string|null}>
     */
    private function yields(\Illuminate\Database\Query\Builder $outputs): array
    {
        $rows = $outputs->join('production_orders as po', 'po.id', '=', 'o.production_order_id')
            ->groupBy('po.item_id')
            ->selectRaw('po.item_id, max(po.item_name) as item, sum(o.good_quantity) as good, sum(o.rejected_quantity) as rejected')
            ->orderByRaw('sum(o.good_quantity) + sum(o.rejected_quantity) desc')->orderBy('po.item_id')->limit(10)->get();

        $units = Item::query()->with('baseUnit:id,code')->whereIn('id', $rows->pluck('item_id')->all())->get(['id', 'base_unit_id'])->keyBy('id');

        return $rows->map(function ($r) use ($units): array {
            $good = bcadd((string) $r->good, '0', 3);
            $rejected = bcadd((string) $r->rejected, '0', 3);
            $made = bcadd($good, $rejected, 3);

            return [
                'item_id' => (int) $r->item_id, 'item' => (string) $r->item, 'unit' => $units->get((int) $r->item_id)?->baseUnit?->code,
                'good' => $good, 'rejected' => $rejected,
                'yield' => bccomp($made, '0', 3) > 0 ? bcadd(bcdiv(bcmul($good, '100', 6), $made, 6), '0.005', 2) : null,
            ];
        })->all();
    }

    /**
     * The late orders, the longest late first, with what each still has to make.
     *
     * @param  \Closure(): Builder<ProductionOrder>  $orders
     * @return list<array{id: int, number: string, item: string, branch: string, planned_end: string, days_late: int, state: string, planned: string, still_to_make: string}>
     */
    private function lateOrders(\Closure $orders, CarbonImmutable $today): array
    {
        $late = $orders()->late($today)->with('location:id,name')->orderBy('planned_end')->orderBy('id')->limit(10)
            ->get(['id', 'order_number', 'item_name', 'location_id', 'planned_end', 'state', 'planned_quantity']);
        $good = $late->isEmpty() ? collect() : DB::table('production_outputs')->whereIn('production_order_id', $late->pluck('id')->all())
            ->groupBy('production_order_id')->selectRaw('production_order_id as id, sum(good_quantity) as good')->pluck('good', 'id');

        return $late->map(function (ProductionOrder $o) use ($good, $today): array {
            $left = bcsub((string) $o->planned_quantity, (string) ($good[$o->id] ?? '0'), 3);

            return [
                'id' => (int) $o->id, 'number' => $o->order_number, 'item' => $o->item_name, 'branch' => (string) ($o->location->name ?? '—'),
                'planned_end' => $o->planned_end->toDateString(), 'days_late' => (int) $o->planned_end->copy()->startOfDay()->diffInDays($today),
                'state' => ProductionOrder::STATES[$o->state] ?? $o->state, 'planned' => bcadd((string) $o->planned_quantity, '0', 3),
                'still_to_make' => bccomp($left, '0', 3) > 0 ? $left : '0.000',
            ];
        })->values()->all();
    }

    /**
     * Approved sales orders due for delivery in the next `DELIVERY_DAYS` days, for items that have a usable bill of materials, beside the stock on hand at the order's branch
     * and what open production orders there will still make. It suggests nothing: whether an order needs production is for the planner to judge (sales do not take stock yet).
     *
     * @return list<array{order_id: int, so_number: string, customer: string, item: string, unit: string|null, quantity: string, delivery_date: string, on_hand: string, still_to_make: string}>
     */
    private function deliveries(User $user, ?int $locationId, CarbonImmutable $today): array
    {
        $made = Bom::query()->usable()->distinct()->pluck('item_id')->map(fn ($id) => (int) $id)->all();

        if ($made === []) {
            return [];
        }

        $lines = $this->salesOrders->restrict(SalesOrder::query(), $user)
            ->join('sales_order_items as l', 'l.sales_order_id', '=', 'sales_orders.id')->whereNull('l.deleted_at')->whereIn('l.item_id', $made)
            ->where('sales_orders.approval_status', 'approved')->where('sales_orders.state', '<>', 'cancelled')
            ->whereBetween('sales_orders.delivery_date', [$today->toDateString(), $today->addDays(self::DELIVERY_DAYS)->toDateString()])
            ->when($locationId !== null, fn (Builder $q) => $q->where('sales_orders.location_id', $locationId))
            ->orderBy('sales_orders.delivery_date')->orderBy('sales_orders.id')->orderBy('l.line_no')->limit(15)
            ->toBase()->get(['sales_orders.id', 'sales_orders.so_number', 'sales_orders.party_name', 'sales_orders.delivery_date', 'sales_orders.location_id', 'l.item_id', 'l.item_name', 'l.unit_id', 'l.quantity']);

        if ($lines->isEmpty()) {
            return [];
        }

        $items = Item::query()->with(['baseUnit:id,code', 'uoms'])->whereIn('id', $lines->pluck('item_id')->unique()->all())->get()->keyBy('id');
        $branches = array_map('intval', Location::query()->pluck('id')->all());
        $stillToMake = $this->planner->stillToMake($branches);

        return $lines->map(function ($l) use ($items, $stillToMake): array {
            $item = $items->get((int) $l->item_id);
            $quantity = bcadd((string) $l->quantity, '0', 3);

            if ($item instanceof Item) {
                try {
                    $quantity = bcadd(bcmul((string) $l->quantity, $this->uom->factor($item, (int) $l->unit_id), 6), '0.0005', 3);
                } catch (UomException) {
                    // a unit the item no longer has: show the quantity as ordered
                }
            }

            return [
                'order_id' => (int) $l->id, 'so_number' => (string) $l->so_number, 'customer' => (string) $l->party_name, 'item' => (string) $l->item_name,
                'unit' => $item?->baseUnit?->code, 'quantity' => $quantity, 'delivery_date' => substr((string) $l->delivery_date, 0, 10),
                'on_hand' => $this->stock->onHand((int) $l->item_id, (int) $l->location_id),
                'still_to_make' => $stillToMake[(int) $l->item_id][(int) $l->location_id] ?? '0.000',
            ];
        })->values()->all();
    }
}
