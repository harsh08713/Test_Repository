<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Support\Collection;
use stdClass;

/**
 * What each item cost to buy from each supplier: the lowest, highest, average (weighted by quantity) and latest rate per **base unit** and how the latest moved from the one before. Read from approved,
 * uncancelled purchase orders; an order line's rate is converted to the item's base unit exactly as the order itself converts it, so a price per box and a price per piece are comparable.
 */
final class PurchaseRateAnalysis extends Report
{
    public function key(): string
    {
        return 'purchase-rate-analysis';
    }

    public function title(): string
    {
        return 'Purchase rate analysis';
    }

    public function description(): string
    {
        return 'The lowest, highest, average and latest purchase rate of each item from each supplier, per base unit, and how the latest rate moved from the order before it.';
    }

    public function group(): string
    {
        return 'Procurement';
    }

    public function permission(): string
    {
        return 'purchase_order.view';
    }

    public function filters(): array
    {
        return ['date', 'branch'];
    }

    public function dateLabel(): string
    {
        return 'Order date';
    }

    public function note(): string
    {
        return 'Approved, uncancelled purchase orders only. Rates are per base unit, before tax (purchase orders carry no GST yet). The average is weighted by quantity; "change" compares the latest order with the one before it for the same item and supplier.';
    }

    public function columns(): array
    {
        return [
            new C('item_code', 'Code'), new C('item_name', 'Item'), new C('supplier_name', 'Supplier'), new C('orders', 'Order lines', C::NUMBER), new C('quantity', 'Quantity'), new C('unit', 'Unit'),
            new C('lowest', 'Lowest rate'), new C('highest', 'Highest rate'), new C('average', 'Average rate'), new C('latest', 'Latest rate'), new C('latest_date', 'Latest order', C::DATE), new C('change_percent', 'Change', C::PERCENT),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $lines = PurchaseOrder::query()
            ->join('purchase_order_items as i', 'i.purchase_order_id', '=', 'purchase_orders.id')
            ->join('items as it', 'it.id', '=', 'i.item_id')->join('units as u', 'u.id', '=', 'it.base_unit_id')
            ->where('purchase_orders.approval_status', 'approved')->where('purchase_orders.state', '<>', 'cancelled')->whereNull('i.deleted_at')
            ->when($input->branch !== null, fn ($q) => $q->where('purchase_orders.location_id', $input->branch))
            ->tap(fn ($q) => $this->between($q, 'purchase_orders.po_date', $input))
            ->orderBy('it.name')->orderBy('i.item_id')->orderBy('purchase_orders.supplier_name')->orderBy('purchase_orders.supplier_ledger_id')->orderBy('purchase_orders.po_date')->orderBy('i.id')
            ->selectRaw('i.item_id, it.code as item_code, it.name as item_name, u.code as unit, purchase_orders.supplier_ledger_id as supplier_id, purchase_orders.supplier_name, purchase_orders.po_date, i.base_quantity, i.amount, i.rate * i.quantity / i.base_quantity as base_rate')
            ->cursor();

        /** @var array<string, array<string, mixed>> $groups */
        $groups = [];

        foreach ($lines as $line) {
            $key = $line->getAttribute('item_id').'|'.$line->getAttribute('supplier_id');
            $rate = bcadd((string) $line->getAttribute('base_rate'), '0', 6);
            $g = $groups[$key] ?? ['item_code' => $line->getAttribute('item_code'), 'item_name' => $line->getAttribute('item_name'), 'supplier_name' => $line->getAttribute('supplier_name'), 'unit' => $line->getAttribute('unit'),
                'orders' => 0, 'quantity' => '0', 'amount' => '0', 'lowest' => $rate, 'highest' => $rate, 'latest' => $rate, 'before' => null, 'latest_date' => null];

            $g['orders']++;
            $g['quantity'] = bcadd($g['quantity'], (string) $line->getAttribute('base_quantity'), 3);
            $g['amount'] = bcadd($g['amount'], (string) $line->getAttribute('amount'), 2);
            $g['lowest'] = bccomp($rate, $g['lowest'], 6) < 0 ? $rate : $g['lowest'];
            $g['highest'] = bccomp($rate, $g['highest'], 6) > 0 ? $rate : $g['highest'];
            $g['before'] = $g['latest_date'] === null ? null : $g['latest'];   // the rate this one replaces
            $g['latest'] = $rate;
            $g['latest_date'] = substr((string) $line->getAttribute('po_date'), 0, 10);
            $groups[$key] = $g;
        }

        return collect($groups)->map(function (array $g): stdClass {
            $average = bccomp($g['quantity'], '0', 3) > 0 ? bcdiv($g['amount'], $g['quantity'], 6) : null;
            $change = $g['before'] !== null && bccomp($g['before'], '0', 6) > 0
                ? bcadd(bcdiv(bcmul(bcsub($g['latest'], $g['before'], 6), '100', 6), $g['before'], 6), bccomp($g['latest'], $g['before'], 6) >= 0 ? '0.05' : '-0.05', 1)
                : null;

            return $this->asRow([
                'item_code' => $g['item_code'], 'item_name' => $g['item_name'], 'supplier_name' => $g['supplier_name'], 'unit' => $g['unit'], 'orders' => $g['orders'], 'quantity' => $this->plain($g['quantity']),
                'lowest' => $this->plain($g['lowest'], 2), 'highest' => $this->plain($g['highest'], 2), 'average' => $average === null ? null : $this->plain($average, 2), 'latest' => $this->plain($g['latest'], 2),
                'latest_date' => $g['latest_date'], 'change_percent' => $change,
            ]);
        })->values();
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->collection($input, $user);

        return [
            'Item and supplier pairs' => number_format($rows->count()),
            'Rates that rose' => number_format($rows->filter(fn (stdClass $r): bool => $r->change_percent !== null && (float) $r->change_percent > 0)->count()),
            'Rates that fell' => number_format($rows->filter(fn (stdClass $r): bool => $r->change_percent !== null && (float) $r->change_percent < 0)->count()),
        ];
    }
}
