<?php

namespace App\Modules\Procurement\Services;

use App\Models\User;
use App\Modules\Procurement\Models\Grn;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The purchase dashboard: what suppliers owe (overdue, due today), what was ordered and received in a period and by month, the biggest suppliers, and order prices against the
 * items' standard cost. Read-only. "Still due" is only `ReorderSuggestions::openLines()` (the reorder list, the material plan and the vendor scorecard read the same lines);
 * orders and receipts are read through their branch scope. Only approved orders that are not cancelled, and approved receipts, count as ordered and received.
 */
final class PurchaseDashboard
{
    public const TREND_MONTHS = 6;

    public function __construct(private readonly ReorderSuggestions $orders, private readonly TenantContext $tenant) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $user, CarbonImmutable $from, CarbonImmutable $to, ?int $locationId = null, ?CarbonInterface $today = null): array
    {
        $today = ($today ?? now())->toDateString();
        $branches = array_map('intval', Location::query()->pluck('id')->all());
        $branches = $locationId === null ? $branches : array_values(array_intersect($branches, [$locationId]));
        $company = $this->tenant->activeCompanyId();
        $lines = $company === null ? [] : $this->orders->openLines($company, $branches);

        $overdue = array_values(array_filter($lines, fn (array $l): bool => $l['expected_date'] !== null && $l['expected_date'] < $today));
        usort($overdue, fn (array $a, array $b): int => [$a['expected_date'], $a['id']] <=> [$b['expected_date'], $b['id']]);
        $dueToday = array_filter($lines, fn (array $l): bool => $l['expected_date'] === $today);

        $ordered = $this->ordered($locationId)->whereBetween('purchase_orders.po_date', [$from->toDateString(), $to->toDateString()]);

        return [
            'cards' => [
                'overdue_lines' => count($overdue),
                'overdue_orders' => count(array_unique(array_column($overdue, 'purchase_order_id'))),
                'due_today' => count($dueToday),
                'open_orders' => count(array_unique(array_column($lines, 'purchase_order_id'))),
                'ordered_value' => bcadd((string) (clone $ordered)->sum('purchase_orders.total_amount'), '0', 2),
                'ordered_count' => (clone $ordered)->count(),
                'received_value' => $this->receivedValue($locationId, $from, $to),
                'awaiting_approval' => PurchaseOrder::query()->where('approval_status', 'pending')->when($locationId !== null, fn ($q) => $q->where('location_id', $locationId))->count(),
            ],
            'trend' => $this->trend($locationId, $to),
            'suppliers' => (clone $ordered)->groupBy('purchase_orders.supplier_ledger_id')
                ->selectRaw('max(purchase_orders.supplier_name) as name, sum(purchase_orders.total_amount) as value')->orderByDesc('value')->limit(8)->toBase()->get()
                ->map(fn ($r): array => ['label' => (string) $r->name, 'value' => bcadd((string) $r->value, '0', 2)])->all(),
            'overdue' => array_map(fn (array $l): array => $l + ['days_late' => (int) CarbonImmutable::parse((string) $l['expected_date'])->diffInDays(CarbonImmutable::parse($today))], array_slice($overdue, 0, 15)),
            'prices' => $user->can('item.view') ? $this->priceDifferences($locationId, $from, $to) : null,
        ];
    }

    /** @return Builder<PurchaseOrder> approved orders that are not cancelled */
    private function ordered(?int $locationId): Builder
    {
        return PurchaseOrder::query()->where('purchase_orders.approval_status', 'approved')->where('purchase_orders.state', '<>', 'cancelled')
            ->when($locationId !== null, fn ($q) => $q->where('purchase_orders.location_id', $locationId));
    }

    /** Accepted quantity × the receipt's cost per base unit, on approved receipts dated in the period. */
    private function receivedValue(?int $locationId, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $sum = Grn::query()->join('grn_items as g', 'g.grn_id', '=', 'grns.id')->whereNull('g.deleted_at')
            ->where('grns.approval_status', 'approved')->whereBetween('grns.grn_date', [$from->toDateString(), $to->toDateString()])
            ->when($locationId !== null, fn ($q) => $q->where('grns.location_id', $locationId))
            ->sum(DB::raw('g.base_accepted * g.unit_cost'));

        return bcadd((string) $sum, '0.005', 2);
    }

    /**
     * Ordered and received value in each of the `TREND_MONTHS` months up to the end of the period.
     *
     * @return array{labels: list<string>, ordered: list<string>, received: list<string>}
     */
    private function trend(?int $locationId, CarbonImmutable $to): array
    {
        $first = $to->startOfMonth()->subMonthsNoOverflow(self::TREND_MONTHS - 1);
        $last = $to->endOfMonth();

        $ordered = $this->ordered($locationId)->whereBetween('purchase_orders.po_date', [$first->toDateString(), $last->toDateString()])
            ->groupByRaw("date_format(purchase_orders.po_date, '%Y-%m')")->selectRaw("date_format(purchase_orders.po_date, '%Y-%m') as month, sum(purchase_orders.total_amount) as value")
            ->toBase()->pluck('value', 'month');

        $received = Grn::query()->join('grn_items as g', 'g.grn_id', '=', 'grns.id')->whereNull('g.deleted_at')->where('grns.approval_status', 'approved')
            ->whereBetween('grns.grn_date', [$first->toDateString(), $last->toDateString()])
            ->when($locationId !== null, fn ($q) => $q->where('grns.location_id', $locationId))
            ->groupByRaw("date_format(grns.grn_date, '%Y-%m')")->selectRaw("date_format(grns.grn_date, '%Y-%m') as month, sum(g.base_accepted * g.unit_cost) as value")
            ->toBase()->pluck('value', 'month');

        $out = ['labels' => [], 'ordered' => [], 'received' => []];

        for ($month = $first; $month->lte($last); $month = $month->addMonthNoOverflow()) {
            $key = $month->format('Y-m');
            $out['labels'][] = $month->format('M Y');
            $out['ordered'][] = bcadd((string) ($ordered[$key] ?? '0'), '0', 2);
            $out['received'][] = bcadd((string) ($received[$key] ?? '0'), '0.005', 2);
        }

        return $out;
    }

    /**
     * Order lines in the period priced away from the item's **current** standard cost (per base unit), the largest difference in value first. Items with no standard cost are
     * left out: there is nothing to compare with. Above standard is positive.
     *
     * @return list<array{purchase_order_id: int, po_number: string, supplier: string, item: string, price: string, standard: string, per_unit: string, difference: string}>
     */
    private function priceDifferences(?int $locationId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->ordered($locationId)->join('purchase_order_items as i', 'i.purchase_order_id', '=', 'purchase_orders.id')->join('items as it', 'it.id', '=', 'i.item_id')
            ->whereNull('i.deleted_at')->whereBetween('purchase_orders.po_date', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('it.standard_cost')->where('it.standard_cost', '>', 0)->where('i.base_quantity', '>', 0)
            ->whereRaw('abs(i.amount - it.standard_cost * i.base_quantity) >= 0.01')
            ->orderByRaw('abs(i.amount - it.standard_cost * i.base_quantity) desc')->orderBy('i.id')->limit(20)
            ->toBase()->get(['purchase_orders.id', 'purchase_orders.po_number', 'purchase_orders.supplier_name', 'i.item_name', 'i.amount', 'i.base_quantity', 'it.standard_cost']);

        return $rows->map(function ($r): array {
            $price = bcdiv((string) $r->amount, (string) $r->base_quantity, 6);
            $perUnit = bcsub($price, (string) $r->standard_cost, 6);

            return [
                'purchase_order_id' => (int) $r->id, 'po_number' => (string) $r->po_number, 'supplier' => (string) $r->supplier_name, 'item' => (string) $r->item_name,
                'price' => $this->round($price, 2), 'standard' => $this->round((string) $r->standard_cost, 2), 'per_unit' => $this->round($perUnit, 2),
                'difference' => $this->round(bcsub((string) $r->amount, bcmul((string) $r->standard_cost, (string) $r->base_quantity, 6), 6), 2),
            ];
        })->all();
    }

    /** Half away from zero. */
    private function round(string $value, int $places): string
    {
        $half = '0.'.str_repeat('0', $places).'5';

        return bcadd($value, str_starts_with($value, '-') ? '-'.$half : $half, $places);
    }
}
