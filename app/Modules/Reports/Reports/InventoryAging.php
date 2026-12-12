<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Inventory\Services\StockAging;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Support\Collection;
use stdClass;

/** How old the stock on hand is, by item and branch: the value in each age band, first in first out. `StockAging`'s own figures; the total agrees with Stock valuation. */
final class InventoryAging extends Report
{
    public function key(): string
    {
        return 'inventory-aging';
    }

    public function title(): string
    {
        return 'Inventory aging';
    }

    public function description(): string
    {
        return 'The value of the stock on hand in each age band (0–30, 31–60, 61–90, 91–180 and over 180 days), by item and branch, with the age of the oldest stock.';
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
        return ['branch'];
    }

    public function startsOnThisMonth(): bool
    {
        return false;
    }

    public function note(): string
    {
        return 'Stock as it stands now. The stock on hand is taken to be the most recent arrivals (first in, first out), so the oldest stock is what is left of the oldest arrivals; a transfer in counts as new stock on the day it is booked. Valued at each pool’s average cost, so the total agrees with Stock valuation.';
    }

    public function columns(): array
    {
        $bands = array_map(fn (array $b): string => $b[2], StockAging::BUCKETS);

        return [
            new C('item_code', 'Code'), new C('item_name', 'Item'), new C('location_name', 'Branch'), new C('quantity', 'On hand'), new C('unit', 'Unit'),
            ...array_map(fn (string $key, string $label): C => new C($key, $label, C::MONEY), array_keys($bands), $bands),
            new C('value', 'Total value', C::MONEY), new C('oldest_days', 'Oldest (days)', C::NUMBER),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        return collect(app(StockAging::class)->onHand($input->branch))->map(function (array $r): stdClass {
            $row = [...$r, 'quantity' => $this->plain($r['quantity'])];

            foreach ($r['buckets'] as $key => $bucket) {
                $row[$key] = $bucket['value'];
            }

            return $this->asRow($row);
        })->values();
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = collect(app(StockAging::class)->onHand($input->branch));
        $total = $rows->reduce(fn (string $c, array $r): string => bcadd($c, $r['value'], 2), '0.00');
        $old = $rows->reduce(fn (string $c, array $r): string => bcadd($c, $r['buckets']['d181']['value'], 2), '0.00');

        return [
            'Stock value (₹)' => number_format((float) $total, 2),
            'Over 180 days (₹)' => number_format((float) $old, 2),
            'Share over 180 days' => bccomp($total, '0', 2) > 0 ? number_format((float) bcdiv(bcmul($old, '100', 4), $total, 4), 1).' %' : '—',
        ];
    }
}
