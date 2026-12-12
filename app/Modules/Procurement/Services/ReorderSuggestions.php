<?php

namespace App\Modules\Procurement\Services;

use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * What to order: for every item and branch with stock levels set, the ones whose stock on hand (plus what is still due on approved orders) is at or
 * below the reorder level. The suggested quantity brings stock up to the maximum; the supplier is the one the item was last ordered from, and the
 * order-by date allows for that supplier's lead time. It only suggests: nothing is ordered.
 */
final class ReorderSuggestions
{
    /**
     * @return list<array{item_id: int, item_code: string|null, item_name: string, location_id: int, location_name: string, on_hand: string, on_order: string, reorder_level: string, maximum_stock: string, suggested: string, supplier_id: int|null, supplier_name: string|null, lead_time_days: int|null, arrives_by: string|null}>
     */
    public function forCompany(int $companyId, ?int $locationId = null): array
    {
        $params = DB::table('item_location_parameters as p')
            ->join('items as i', 'i.id', '=', 'p.item_id')->join('locations as l', 'l.id', '=', 'p.location_id')
            ->where('p.company_id', $companyId)->whereNull('p.deleted_at')->whereNull('i.deleted_at')
            ->where('i.approval_status', 'approved')->where('i.status', 'active')
            ->when($locationId !== null, fn ($q) => $q->where('p.location_id', $locationId))
            ->orderBy('i.name')->orderBy('l.name')
            ->get(['p.item_id', 'p.location_id', 'p.reorder_level', 'p.maximum_stock', 'i.name as item_name', 'i.code as item_code', 'l.name as location_name']);

        $rows = [];

        foreach ($params as $p) {
            $onHand = bcadd((string) DB::table('stock_balances')->where('company_id', $companyId)->where('item_id', $p->item_id)->where('location_id', $p->location_id)->sum('quantity'), '0', 3);
            $onOrder = $this->onOrder($companyId, (int) $p->item_id, (int) $p->location_id);

            if (bccomp(bcadd($onHand, $onOrder, 3), (string) $p->reorder_level, 3) > 0) {
                continue;   // enough, counting what is coming
            }

            $suggested = bcsub((string) $p->maximum_stock, bcadd($onHand, $onOrder, 3), 3);

            if (bccomp($suggested, '0', 3) <= 0) {
                continue;
            }

            $supplier = $this->lastSupplier($companyId, (int) $p->item_id);
            $lead = $supplier?->lead_time_days;

            $rows[] = [
                'item_id' => (int) $p->item_id, 'item_code' => $p->item_code, 'item_name' => (string) $p->item_name,
                'location_id' => (int) $p->location_id, 'location_name' => (string) $p->location_name,
                'on_hand' => $onHand, 'on_order' => $onOrder, 'reorder_level' => bcadd((string) $p->reorder_level, '0', 3), 'maximum_stock' => bcadd((string) $p->maximum_stock, '0', 3),
                'suggested' => $suggested, 'supplier_id' => $supplier?->id, 'supplier_name' => $supplier?->name, 'lead_time_days' => $lead === null ? null : (int) $lead,
                // if the order goes out today, the goods can be here by this date
                'arrives_by' => $lead === null ? null : now()->addDays((int) $lead)->toDateString(),
            ];
        }

        return $rows;
    }

    /** Base quantity still due at a branch on approved, open orders (ordered less received, never below zero). */
    private function onOrder(int $companyId, int $itemId, int $locationId): string
    {
        return $this->dueOnOrders($companyId, [$locationId], [$itemId])[$itemId][$locationId]['quantity'] ?? '0.000';
    }

    /**
     * What is still due from suppliers, for every item at the given branches (all the company's items when `$itemIds` is null): the ordered quantity of each approved, open order line less
     * what pending and approved receipts have taken, never below zero, in base units — the one place "due on orders" is worked out (the reorder list and the material plan both read it).
     * `last_expected` is the latest expected date among the lines still owing: the supply is complete only when that one arrives.
     *
     * @param  list<int>  $locationIds  branches to look at (the caller passes only the ones the person works in)
     * @param  list<int>|null  $itemIds
     * @return array<int, array<int, array{quantity: string, last_expected: string|null}>> item id => branch id => due
     */
    public function dueOnOrders(int $companyId, array $locationIds, ?array $itemIds = null): array
    {
        $due = [];

        foreach ($this->openLines($companyId, $locationIds, $itemIds) as $line) {
            $was = $due[$line['item_id']][$line['location_id']] ?? ['quantity' => '0.000', 'last_expected' => null];

            $due[$line['item_id']][$line['location_id']] = [
                'quantity' => bcadd($was['quantity'], $line['left'], 3),
                'last_expected' => $line['expected_date'] !== null && ($was['last_expected'] === null || $line['expected_date'] > $was['last_expected']) ? $line['expected_date'] : $was['last_expected'],
            ];
        }

        return $due;
    }

    /**
     * The order lines that still owe goods: approved, open orders at the given branches, each with what is left to receive in base units (the ordered quantity less what pending and approved
     * receipts have taken; a line that is fully received is not listed). The vendor scorecard reads the same lines, so "overdue" and "due" can never disagree.
     *
     * @param  list<int>  $locationIds
     * @param  list<int>|null  $itemIds
     * @return list<array{id: int, purchase_order_id: int, po_number: string, item_id: int, item_name: string, location_id: int, supplier_id: int, supplier_name: string, expected_date: string|null, left: string}>
     */
    public function openLines(int $companyId, array $locationIds, ?array $itemIds = null): array
    {
        if ($locationIds === []) {
            return [];
        }

        $lines = DB::table('purchase_order_items as i')->join('purchase_orders as o', 'o.id', '=', 'i.purchase_order_id')
            ->where('o.company_id', $companyId)->whereIn('o.location_id', $locationIds)
            ->when($itemIds !== null, fn ($q) => $q->whereIn('i.item_id', $itemIds ?? []))
            ->where('o.approval_status', 'approved')->where('o.state', 'open')->whereNull('o.deleted_at')->whereNull('i.deleted_at')
            ->get(['i.id', 'i.purchase_order_id', 'o.po_number', 'i.item_id', 'i.item_name', 'o.location_id', 'o.supplier_ledger_id', 'o.supplier_name', 'i.base_quantity', 'o.expected_date']);

        $received = [];

        foreach ($lines->pluck('id')->chunk(1000) as $ids) {
            foreach (DB::table('grn_items as g')->join('grns as h', 'h.id', '=', 'g.grn_id')
                ->whereIn('g.purchase_order_item_id', $ids->all())->whereIn('h.approval_status', ['pending', 'approved'])->whereNull('h.deleted_at')->whereNull('g.deleted_at')
                ->groupBy('g.purchase_order_item_id')->selectRaw('g.purchase_order_item_id as line, sum(g.base_received) as quantity')->get() as $row) {
                $received[(int) $row->line] = (string) $row->quantity;
            }
        }

        $open = [];

        foreach ($lines as $line) {
            $left = bcsub((string) $line->base_quantity, $received[(int) $line->id] ?? '0', 3);

            if (bccomp($left, '0', 3) > 0) {
                $open[] = [
                    'id' => (int) $line->id, 'purchase_order_id' => (int) $line->purchase_order_id, 'po_number' => (string) $line->po_number,
                    'item_id' => (int) $line->item_id, 'item_name' => (string) $line->item_name, 'location_id' => (int) $line->location_id,
                    'supplier_id' => (int) $line->supplier_ledger_id, 'supplier_name' => (string) $line->supplier_name,
                    'expected_date' => $line->expected_date === null ? null : substr((string) $line->expected_date, 0, 10), 'left' => $left,
                ];
            }
        }

        return $open;
    }

    /** The supplier an item was last ordered from on an approved, open order (its name and lead time come with the ledger). */
    public function supplierFor(int $companyId, int $itemId): ?Ledger
    {
        return $this->lastSupplier($companyId, $itemId);
    }

    private function lastSupplier(int $companyId, int $itemId): ?Ledger
    {
        $ledgerId = DB::table('purchase_order_items as i')->join('purchase_orders as o', 'o.id', '=', 'i.purchase_order_id')
            ->where('o.company_id', $companyId)->where('i.item_id', $itemId)->where('o.approval_status', 'approved')->where('o.state', 'open')
            ->whereNull('o.deleted_at')->whereNull('i.deleted_at')
            ->orderByDesc('o.po_date')->orderByDesc('o.id')->value('o.supplier_ledger_id');

        return $ledgerId === null ? null : Ledger::withoutGlobalScopes(Tenancy::SCOPES)->find($ledgerId);
    }
}
