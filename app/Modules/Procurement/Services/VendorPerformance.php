<?php

namespace App\Modules\Procurement\Services;

use App\Modules\Procurement\Models\Grn;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonInterface;

/**
 * How well each supplier performed over a period: **delivery**, **quality** and **price**, each a mark out of 100, and a weighted score and a grade from them. It is read from the receipts
 * and orders and writes nothing — a number here is a rating of the figures, never a decision about the supplier.
 *
 * * **Delivery** — a receipt line counts as *on time* when the goods were received on or before the order's expected date. A line still owing past its expected date (an approved, open order)
 *   counts as late too, so a supplier that never delivers is not rated well for the few things it did bring. Mark = on-time lines ÷ (received lines + overdue open lines).
 * * **Quality** — the value of the goods accepted ÷ the value of everything received (accepted + rejected), at the order's cost. Valued, not counted, so a kilogram of one thing is never added to a box of another.
 * * **Price** — the value ordered ÷ what the same quantities would cost at the items' standard cost (only items that have one). At or below standard the mark is 100; each 1 % above takes off the company's
 *   `vendors.price_penalty` points (2 by default).
 *
 * Only **approved** receipts and **approved, uncancelled** orders count. The score is the weighted average (`vendors.weight_*`) of the marks that could be worked out; with none, the supplier is "Not rated".
 * Only the branches the signed-in person works in are looked at (the models' scopes). Money and percentages are strings (bcmath), never floats.
 */
final class VendorPerformance
{
    public const NOT_RATED = 'Not rated';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly TenantContext $tenant,
        private readonly ReorderSuggestions $orders,
    ) {}

    /**
     * @param  string  $from  first day (Y-m-d), by receipt date for deliveries and quality, by order date for price, by expected date for overdue lines
     * @param  string  $to  last day (Y-m-d)
     * @return list<array<string, mixed>> best score first; suppliers that could not be rated last
     */
    public function forPeriod(string $from, string $to, ?int $locationId = null, ?CarbonInterface $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay()->toDateString();
        $company = (int) $this->tenant->activeCompanyId();
        $weights = $this->weights($company);

        /** @var array<int, array<string, mixed>> $figures */
        $figures = [];
        $blank = fn (int $id, string $name): array => ['supplier_id' => $id, 'supplier_name' => $name, 'deliveries' => 0, 'on_time' => 0, 'late_days' => 0, 'overdue' => 0,
            'received_value' => '0', 'accepted_value' => '0', 'ordered_value' => '0', 'standard_value' => '0'];

        foreach (Grn::query()->join('grn_items as gi', 'gi.grn_id', '=', 'grns.id')->join('purchase_orders as po', 'po.id', '=', 'grns.purchase_order_id')
            ->where('grns.approval_status', 'approved')->whereBetween('grns.grn_date', [$from, $to])->whereNull('gi.deleted_at')
            ->when($locationId !== null, fn ($q) => $q->where('grns.location_id', $locationId))
            ->groupBy('grns.supplier_ledger_id')
            ->selectRaw('grns.supplier_ledger_id as supplier_id, max(grns.supplier_name) as supplier_name, count(*) as deliveries, sum(case when grns.grn_date <= po.expected_date then 1 else 0 end) as on_time, sum(case when grns.grn_date > po.expected_date then datediff(grns.grn_date, po.expected_date) else 0 end) as late_days, sum(gi.base_received * gi.unit_cost) as received_value, sum(gi.base_accepted * gi.unit_cost) as accepted_value')
            ->get() as $row) {
            $id = (int) $row->getAttribute('supplier_id');
            $figures[$id] = ['deliveries' => (int) $row->getAttribute('deliveries'), 'on_time' => (int) $row->getAttribute('on_time'), 'late_days' => (int) $row->getAttribute('late_days'),
                'received_value' => (string) $row->getAttribute('received_value'), 'accepted_value' => (string) $row->getAttribute('accepted_value')] + $blank($id, (string) $row->getAttribute('supplier_name'));
        }

        // lines still owing past their expected date (the branches the person works in; one branch when asked)
        $branches = array_map('intval', Location::query()->pluck('id')->all());
        $branches = $locationId === null ? $branches : array_values(array_intersect($branches, [$locationId]));

        foreach ($this->orders->openLines($company, $branches) as $line) {
            if ($line['expected_date'] === null || $line['expected_date'] >= $today || $line['expected_date'] < $from || $line['expected_date'] > $to) {
                continue;
            }

            $figures[$line['supplier_id']] ??= $blank($line['supplier_id'], $line['supplier_name']);
            $figures[$line['supplier_id']]['overdue']++;
        }

        foreach (PurchaseOrder::query()->join('purchase_order_items as i', 'i.purchase_order_id', '=', 'purchase_orders.id')->join('items as it', 'it.id', '=', 'i.item_id')
            ->where('purchase_orders.approval_status', 'approved')->where('purchase_orders.state', '<>', 'cancelled')->whereBetween('purchase_orders.po_date', [$from, $to])
            ->whereNull('i.deleted_at')->whereNotNull('it.standard_cost')->where('it.standard_cost', '>', 0)
            ->when($locationId !== null, fn ($q) => $q->where('purchase_orders.location_id', $locationId))
            ->groupBy('purchase_orders.supplier_ledger_id')
            ->selectRaw('purchase_orders.supplier_ledger_id as supplier_id, max(purchase_orders.supplier_name) as supplier_name, sum(i.amount) as ordered_value, sum(it.standard_cost * i.base_quantity) as standard_value')
            ->get() as $row) {
            $id = (int) $row->getAttribute('supplier_id');
            $figures[$id] ??= $blank($id, (string) $row->getAttribute('supplier_name'));
            $figures[$id]['ordered_value'] = (string) $row->getAttribute('ordered_value');
            $figures[$id]['standard_value'] = (string) $row->getAttribute('standard_value');
        }

        $rows = [];

        foreach ($figures as $f) {
            $late = $f['deliveries'] - $f['on_time'];
            $marks = self::marks($f, $weights);

            $rows[] = [
                'supplier_id' => $f['supplier_id'], 'supplier_name' => $f['supplier_name'],
                'deliveries' => $f['deliveries'], 'on_time' => $f['on_time'], 'late' => $late, 'overdue_open' => $f['overdue'],
                'average_days_late' => $late > 0 ? bcadd(bcdiv((string) $f['late_days'], (string) $late, 4), '0.05', 1) : null,
                'received_value' => bcadd($f['received_value'], '0', 2), 'rejected_value' => bcadd(bcsub($f['received_value'], $f['accepted_value'], 6), '0', 2),
                'ordered_value' => bcadd($f['ordered_value'], '0', 2),
                ...$marks,
                'grade' => self::grade($marks['score'], $weights),
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$a['score'] === null ? 1 : 0, $a['score'] === null ? 0 : -(float) $a['score'], $a['supplier_name'], $a['supplier_id']]
            <=> [$b['score'] === null ? 1 : 0, $b['score'] === null ? 0 : -(float) $b['score'], $b['supplier_name'], $b['supplier_id']]);

        return $rows;
    }

    /**
     * The three marks and the weighted score, from one supplier's figures. Pure: no queries, so a figure can be checked by hand.
     *
     * @param  array<string, mixed>  $f  deliveries, on_time, overdue, received_value, accepted_value, ordered_value, standard_value
     * @param  array{delivery: int, quality: int, price: int, penalty: int, a: int, b: int, c: int}  $weights
     * @return array{on_time_percent: string|null, quality_percent: string|null, price_index: string|null, price_mark: string|null, score: string|null}
     */
    public static function marks(array $f, array $weights): array
    {
        $counted = (int) $f['deliveries'] + (int) $f['overdue'];
        $onTime = $counted > 0 ? self::round1(bcdiv(bcmul((string) $f['on_time'], '100', 6), (string) $counted, 6)) : null;

        $quality = bccomp((string) $f['received_value'], '0', 6) > 0 ? self::round1(bcdiv(bcmul((string) $f['accepted_value'], '100', 6), (string) $f['received_value'], 6)) : null;

        $index = bccomp((string) $f['standard_value'], '0', 6) > 0 ? self::round1(bcdiv(bcmul((string) $f['ordered_value'], '100', 6), (string) $f['standard_value'], 6)) : null;
        $price = null;

        if ($index !== null) {
            $lost = bcmul(bccomp($index, '100', 1) > 0 ? bcsub($index, '100', 1) : '0', (string) $weights['penalty'], 1);
            $price = bccomp($lost, '100', 1) >= 0 ? '0.0' : bcsub('100', $lost, 1);
        }

        $marks = ['delivery' => $onTime, 'quality' => $quality, 'price' => $price];
        $sum = '0';
        $total = 0;

        foreach ($marks as $name => $mark) {
            if ($mark !== null && $weights[$name] > 0) {
                $sum = bcadd($sum, bcmul($mark, (string) $weights[$name], 6), 6);
                $total += $weights[$name];
            }
        }

        // the delivery mark is the on-time percentage and the quality mark is the accepted percentage; the price mark is worked from the index
        return [
            'on_time_percent' => $onTime, 'quality_percent' => $quality, 'price_index' => $index, 'price_mark' => $price,
            'score' => $total > 0 ? self::round1(bcdiv($sum, (string) $total, 6)) : null,
        ];
    }

    /** @param  array{delivery: int, quality: int, price: int, penalty: int, a: int, b: int, c: int}  $weights */
    public static function grade(?string $score, array $weights): string
    {
        return match (true) {
            $score === null => self::NOT_RATED,
            bccomp($score, (string) $weights['a'], 1) >= 0 => 'A',
            bccomp($score, (string) $weights['b'], 1) >= 0 => 'B',
            bccomp($score, (string) $weights['c'], 1) >= 0 => 'C',
            default => 'D',
        };
    }

    /** @return array{delivery: int, quality: int, price: int, penalty: int, a: int, b: int, c: int} */
    public function weights(int $companyId): array
    {
        $int = fn (string $key): int => max(0, (int) $this->settings->get($key, $companyId));

        return ['delivery' => $int('vendors.weight_delivery'), 'quality' => $int('vendors.weight_quality'), 'price' => $int('vendors.weight_price'), 'penalty' => $int('vendors.price_penalty'),
            'a' => $int('vendors.grade_a'), 'b' => $int('vendors.grade_b'), 'c' => $int('vendors.grade_c')];
    }

    /** One decimal, half up (a value is never negative here). */
    private static function round1(string $value): string
    {
        return bcadd($value, '0.05', 1);
    }
}
