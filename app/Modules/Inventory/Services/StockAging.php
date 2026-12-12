<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Masters\Models\Item;
use App\Modules\Shared\Models\Location;
use Carbon\CarbonInterface;

/**
 * How old the stock on hand is. The stock is taken to be **the most recent arrivals** (first in, first out: what came in longest ago is what was used first), so a pool of 100 with 30 received
 * yesterday and 200 a year ago is 30 that are a day old and 70 that are 365 days old. An arrival is a receipt, stock found, or a transfer in; a transfer arrives as new stock on the day it is booked.
 *
 * Quantities and values are the stock balances' own: each pool (branch × item × batch) is valued at its average cost and the buckets of a pool add up to its balance exactly (any rounding goes to
 * the oldest part), so the total agrees with *Stock valuation*. It describes stock as it stands now and writes nothing.
 */
final class StockAging
{
    /** @var array<string, array{0: int, 1: int|null, 2: string}> bucket key => [from day, to day, label] */
    public const BUCKETS = [
        'd30' => [0, 30, '0–30 days'], 'd60' => [31, 60, '31–60 days'], 'd90' => [61, 90, '61–90 days'], 'd180' => [91, 180, '91–180 days'], 'd181' => [181, null, 'Over 180 days'],
    ];

    private const ARRIVALS = [StockMovement::RECEIPT, StockMovement::ADJUSTMENT_IN, StockMovement::TRANSFER_IN];

    /**
     * @return list<array{item_id: int, item_code: string|null, item_name: string, unit: string|null, location_id: int, location_name: string, quantity: string, value: string, oldest_days: int, buckets: array<string, array{quantity: string, value: string}>}>
     */
    public function onHand(?int $locationId = null, ?CarbonInterface $today = null, ?int $companyId = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();

        /** @var array<string, array{quantity: string, value: string}> $pools */
        $pools = [];

        foreach (StockBalance::query()->where('quantity', '>', 0)->when($locationId !== null, fn ($q) => $q->where('location_id', $locationId))
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))->get(['location_id', 'item_id', 'batch_key', 'quantity', 'value']) as $balance) {
            $pools[$balance->location_id.'|'.$balance->item_id.'|'.$balance->batch_key] = ['quantity' => bcadd((string) $balance->quantity, '0', 3), 'value' => bcadd((string) $balance->value, '0', 2)];
        }

        if ($pools === []) {
            return [];
        }

        /** @var array<string, array{quantity: string, value: string, buckets: array<string, array{quantity: string, value: string}>, oldest: int}> $places item × branch */
        $places = [];
        /** @var array<string, string> $left what of each pool is not yet covered by an arrival */
        $left = [];
        /** @var array<string, list<array{quantity: string, days: int}>> $chunks each pool's arrivals that its stock is made of, newest first */
        $chunks = [];

        $arrivals = StockMovement::query()
            ->join('stock_balances as b', function ($join) {
                $join->on('b.company_id', '=', 'stock_movements.company_id')->on('b.location_id', '=', 'stock_movements.location_id')->on('b.item_id', '=', 'stock_movements.item_id')
                    ->whereRaw('b.batch_key = coalesce(stock_movements.batch_id, 0)');
            })
            ->where('b.quantity', '>', 0)->whereIn('stock_movements.movement_type', self::ARRIVALS)->where('stock_movements.quantity', '>', 0)
            ->when($locationId !== null, fn ($q) => $q->where('stock_movements.location_id', $locationId))
            ->when($companyId !== null, fn ($q) => $q->where('stock_movements.company_id', $companyId))
            ->orderByDesc('stock_movements.moved_at')->orderByDesc('stock_movements.id')   // newest first: that is what the stock on hand is made of
            ->select(['stock_movements.location_id', 'stock_movements.item_id', 'stock_movements.batch_id', 'stock_movements.quantity', 'stock_movements.moved_at'])
            ->cursor();

        foreach ($arrivals as $move) {
            $at = $move->location_id.'|'.$move->item_id.'|'.($move->batch_id ?? 0);

            if (! isset($pools[$at])) {
                continue;
            }

            $left[$at] ??= $pools[$at]['quantity'];

            if (bccomp($left[$at], '0', 3) <= 0) {
                continue;   // this pool's stock is already accounted for by newer arrivals
            }

            $take = bccomp((string) $move->quantity, $left[$at], 3) < 0 ? bcadd((string) $move->quantity, '0', 3) : $left[$at];
            $chunks[$at][] = ['quantity' => $take, 'days' => max(0, (int) $move->moved_at->copy()->startOfDay()->diffInDays($today, false))];
            $left[$at] = bcsub($left[$at], $take, 3);
        }

        foreach ($pools as $at => $pool) {   // a pool with no arrival on record (it cannot normally happen) has an unknown age, so it is shown as the oldest
            $this->place($places, $at, $pool, $chunks[$at] ?? [], $left[$at] ?? $pool['quantity']);
        }

        return $this->rows($places);
    }

    /**
     * Put one pool's chunks into buckets and add them to its item × branch.
     *
     * @param  array<string, array{quantity: string, value: string, buckets: array<string, array{quantity: string, value: string}>, oldest: int}>  $places
     * @param  array{quantity: string, value: string}  $pool
     * @param  list<array{quantity: string, days: int}>  $chunks  newest first
     */
    private function place(array &$places, string $poolKey, array $pool, array $chunks, string $unplaced): void
    {
        [$location, $item] = explode('|', $poolKey);
        $placeKey = $location.'|'.$item;

        if (bccomp($unplaced, '0', 3) > 0) {   // not covered by an arrival: treated as the oldest stock there is
            $chunks[] = ['quantity' => $unplaced, 'days' => PHP_INT_MAX];
        }

        $average = bcdiv($pool['value'], $pool['quantity'], 8);
        $assigned = '0';
        $last = count($chunks) - 1;

        $places[$placeKey] ??= ['quantity' => '0.000', 'value' => '0.00', 'buckets' => array_map(fn () => ['quantity' => '0.000', 'value' => '0.00'], self::BUCKETS), 'oldest' => 0];

        foreach ($chunks as $i => $chunk) {
            $value = $i === $last ? bcsub($pool['value'], $assigned, 2) : bcadd(bcmul($chunk['quantity'], $average, 8), '0.005', 2);
            $assigned = bcadd($assigned, $value, 2);
            $bucket = $this->bucketFor($chunk['days']);

            $places[$placeKey]['buckets'][$bucket] = [
                'quantity' => bcadd($places[$placeKey]['buckets'][$bucket]['quantity'], $chunk['quantity'], 3),
                'value' => bcadd($places[$placeKey]['buckets'][$bucket]['value'], $value, 2),
            ];
            $places[$placeKey]['oldest'] = max($places[$placeKey]['oldest'], $chunk['days'] === PHP_INT_MAX ? 181 : $chunk['days']);
        }

        $places[$placeKey]['quantity'] = bcadd($places[$placeKey]['quantity'], $pool['quantity'], 3);
        $places[$placeKey]['value'] = bcadd($places[$placeKey]['value'], $pool['value'], 2);
    }

    private function bucketFor(int $days): string
    {
        foreach (self::BUCKETS as $key => [$from, $to]) {
            if ($days >= $from && ($to === null || $days <= $to)) {
                return $key;
            }
        }

        return 'd181';
    }

    /**
     * @param  array<string, array{quantity: string, value: string, buckets: array<string, array{quantity: string, value: string}>, oldest: int}>  $places
     * @return list<array{item_id: int, item_code: string|null, item_name: string, unit: string|null, location_id: int, location_name: string, quantity: string, value: string, oldest_days: int, buckets: array<string, array{quantity: string, value: string}>}>
     */
    private function rows(array $places): array
    {
        $itemIds = array_values(array_unique(array_map(fn (string $k): int => (int) explode('|', $k)[1], array_keys($places))));
        $items = Item::query()->with('baseUnit:id,code')->whereIn('id', $itemIds)->get()->keyBy('id');
        $names = Location::query()->pluck('name', 'id');
        $rows = [];

        foreach ($places as $placeKey => $place) {
            [$location, $itemId] = array_map('intval', explode('|', $placeKey));
            $item = $items[$itemId] ?? null;

            if ($item === null) {
                continue;
            }

            $rows[] = [
                'item_id' => $itemId, 'item_code' => $item->code, 'item_name' => $item->name, 'unit' => $item->baseUnit?->code,
                'location_id' => $location, 'location_name' => (string) ($names[$location] ?? ''),
                'quantity' => $place['quantity'], 'value' => $place['value'], 'oldest_days' => $place['oldest'], 'buckets' => $place['buckets'],
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$a['item_name'], $a['item_id'], $a['location_id']] <=> [$b['item_name'], $b['item_id'], $b['location_id']]);

        return $rows;
    }
}
