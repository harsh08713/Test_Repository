<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Shared\Services\SettingsService;
use Carbon\CarbonInterface;

/**
 * Two ways of sorting the stock on hand, worked out here and nowhere else (FORMULAS.md `abc_class`, `fsn_class`):
 *
 *  - **ABC by value**: items ranked by the value of their stock on hand, most valuable first; an item is A while the value of the items ranked before it is below
 *    `inventory.abc_a_percent` of the total (so the item that crosses the line is still A), B below `inventory.abc_b_percent`, C after that.
 *  - **Fast, slow, non-moving**: what went out of the branch (issues and transfers out — not scrap, write-offs or count adjustments) in the last `inventory.fsn_days`
 *    days, against the stock on hand now: nothing out is non-moving; out ≥ `inventory.fsn_fast_percent` % of on hand is fast; anything else is slow.
 *
 * Only items with stock on hand are classified. Reads go through the balances' and movements' branch scope, so a person sees their own branches only.
 */
final class StockClassification
{
    public const ABC = ['A' => 'A — most of the value', 'B' => 'B — middle', 'C' => 'C — the rest'];

    public const FSN = ['fast' => 'Fast-moving', 'slow' => 'Slow-moving', 'non' => 'Non-moving'];

    /** What counts as stock going out of a branch to be used. */
    public const OUTWARD = [StockMovement::ISSUE, StockMovement::TRANSFER_OUT];

    public function __construct(private readonly SettingsService $settings) {}

    /**
     * Every item in stock with its quantity, value, quantity out in the window and both classes.
     *
     * @return array<int, array{item_id: int, quantity: string, value: string, out: string, abc: string, fsn: string}> item id => row, most valuable first
     */
    public function classify(?int $locationId = null, ?CarbonInterface $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $days = max(1, (int) $this->settings->get('inventory.fsn_days'));

        $stock = [];

        foreach (StockBalance::query()->where('quantity', '>', 0)->when($locationId !== null, fn ($q) => $q->where('location_id', $locationId))
            ->groupBy('item_id')->selectRaw('item_id, sum(quantity) as quantity, sum(value) as value')->toBase()->get() as $row) {
            $stock[(int) $row->item_id] = ['quantity' => bcadd((string) $row->quantity, '0', 3), 'value' => bcadd((string) $row->value, '0', 2)];
        }

        if ($stock === []) {
            return [];
        }

        $out = [];

        foreach (StockMovement::query()->whereIn('movement_type', self::OUTWARD)->where('moved_at', '>=', $today->copy()->subDays($days))
            ->when($locationId !== null, fn ($q) => $q->where('location_id', $locationId))
            ->whereIn('item_id', array_keys($stock))
            ->groupBy('item_id')->selectRaw('item_id, sum(abs(quantity)) as quantity')->toBase()->get() as $row) {
            $out[(int) $row->item_id] = bcadd((string) $row->quantity, '0', 3);
        }

        $abc = self::abc(array_map(fn (array $s): string => $s['value'], $stock), (int) $this->settings->get('inventory.abc_a_percent'), (int) $this->settings->get('inventory.abc_b_percent'));
        $fast = max(1, (int) $this->settings->get('inventory.fsn_fast_percent'));
        $rows = [];

        foreach ($abc as $itemId => $class) {
            $moved = $out[$itemId] ?? '0.000';
            $rows[$itemId] = [
                'item_id' => $itemId, 'quantity' => $stock[$itemId]['quantity'], 'value' => $stock[$itemId]['value'], 'out' => $moved,
                'abc' => $class, 'fsn' => self::fsn($stock[$itemId]['quantity'], $moved, $fast),
            ];
        }

        return $rows;
    }

    /**
     * Counts and value per class, every class present (zero when empty), in the order of the class lists.
     *
     * @param  array<int, array{value: string, abc: string, fsn: string}>  $rows
     * @return array{abc: array<string, array{label: string, items: int, value: string}>, fsn: array<string, array{label: string, items: int, value: string}>}
     */
    public static function summary(array $rows): array
    {
        $sum = function (array $labels, string $key) use ($rows): array {
            $out = [];

            foreach ($labels as $class => $label) {
                $in = array_filter($rows, fn (array $r): bool => $r[$key] === $class);
                $out[$class] = ['label' => $label, 'items' => count($in), 'value' => array_reduce($in, fn (string $carry, array $r): string => bcadd($carry, $r['value'], 2), '0.00')];
            }

            return $out;
        };

        return ['abc' => $sum(self::ABC, 'abc'), 'fsn' => $sum(self::FSN, 'fsn')];
    }

    /**
     * The ABC class of each item from its stock value (pure).
     *
     * @param  array<int, string>  $values  item id => value of its stock
     * @return array<int, string> item id => A|B|C, most valuable first (ties by item id)
     */
    public static function abc(array $values, int $aPercent, int $bPercent): array
    {
        $aPercent = max(1, min(99, $aPercent));
        $bPercent = max($aPercent, min(100, $bPercent));

        uksort($values, fn (int $x, int $y): int => bccomp($values[$y], $values[$x], 2) ?: $x <=> $y);

        $total = array_reduce($values, fn (string $carry, string $v): string => bcadd($carry, bccomp($v, '0', 2) > 0 ? $v : '0', 2), '0.00');
        $before = '0.00';
        $classes = [];

        foreach ($values as $itemId => $value) {
            $share = bccomp($total, '0', 2) > 0 ? bcdiv(bcmul($before, '100', 6), $total, 6) : '100';
            $classes[$itemId] = match (true) {
                bccomp($share, (string) $aPercent, 6) < 0 => 'A',
                bccomp($share, (string) $bPercent, 6) < 0 => 'B',
                default => 'C',
            };
            $before = bcadd($before, bccomp($value, '0', 2) > 0 ? $value : '0', 2);
        }

        return $classes;
    }

    /** Fast, slow or non-moving from the quantity on hand and the quantity that went out in the window (pure). */
    public static function fsn(string $onHand, string $out, int $fastPercent): string
    {
        if (bccomp($out, '0', 3) <= 0) {
            return 'non';
        }

        return bccomp(bcmul($out, '100', 3), bcmul($onHand, (string) max(1, $fastPercent), 3), 3) >= 0 ? 'fast' : 'slow';
    }
}
