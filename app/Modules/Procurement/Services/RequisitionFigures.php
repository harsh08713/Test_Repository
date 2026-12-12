<?php

namespace App\Modules\Procurement\Services;

use App\Modules\Procurement\Models\PurchaseRequisition;
use Illuminate\Support\Facades\DB;

/**
 * The one place a requisition's figures are worked out (FORMULAS.md `requisition.open_qty`). A requisition line is **ordered** by the purchase order lines
 * that name it, on orders that are not cancelled — a draft, waiting or sent-back order counts as well as an approved one, so two buyers cannot each make an order for
 * the same need. **Open** = requested − ordered (base units, never below zero) while the requisition is approved and open; a closed or cancelled
 * requisition has nothing open. Nothing here is stored: cancelling an order gives its quantity back at once.
 *
 * The requisition screens, the purchase order form and service, the reorder list, the Today tile and the register all read these methods (or `ORDERED_SQL`).
 */
final class RequisitionFigures
{
    /** Base quantity on live purchase order lines for the requisition line aliased `ri` — the SQL twin of `lines()`, for a list's filter or a report. */
    public const ORDERED_SQL = "(select coalesce(sum(oi.base_quantity), 0) from purchase_order_items oi join purchase_orders o on o.id = oi.purchase_order_id where oi.purchase_requisition_item_id = ri.id and oi.deleted_at is null and o.deleted_at is null and o.state <> 'cancelled')";

    /**
     * Each line of the requisition: what was asked for, what is on approved orders, on orders not approved yet, in all, and what is still open (base units, 3 decimals).
     *
     * @return array<int, array{requested: string, approved: string, waiting: string, ordered: string, open: string}> requisition line id => figures
     */
    public function lines(PurchaseRequisition $requisition): array
    {
        $lines = DB::table('purchase_requisition_items')->where('purchase_requisition_id', $requisition->getKey())->whereNull('deleted_at')->orderBy('line_no')->get(['id', 'base_quantity']);
        $onOrders = $this->onOrders($lines->pluck('id')->map(fn ($id) => (int) $id)->all());
        $open = $requisition->isOrderable();
        $figures = [];

        foreach ($lines as $line) {
            $id = (int) $line->id;
            $approved = $onOrders[$id]['approved'] ?? '0.000';
            $waiting = $onOrders[$id]['waiting'] ?? '0.000';
            $ordered = bcadd($approved, $waiting, 3);
            $requested = bcadd((string) $line->base_quantity, '0', 3);

            $figures[$id] = ['requested' => $requested, 'approved' => $approved, 'waiting' => $waiting, 'ordered' => $ordered, 'open' => $open ? self::openOf($requested, $ordered) : '0.000'];
        }

        return $figures;
    }

    /**
     * What live orders hold of each requisition line, split by whether the order is approved.
     *
     * With `$lock` the **order lines** are read with a locking read: inside a transaction that already holds the requisition's row lock, a plain read could be the
     * snapshot from before a competing order committed. Only the lines are locked, never the orders' own rows — an order being changed holds its row while it
     * waits for this requisition's lock, and locking that row here would deadlock the two. The orders' state is then read plainly: an order cancelled meanwhile
     * still counts, which only ever refuses more, never allows too much (a cancelled order never comes back).
     *
     * @param  list<int>  $lineIds
     * @return array<int, array{approved: string, waiting: string}>
     */
    public function onOrders(array $lineIds, ?int $exceptOrderId = null, bool $lock = false): array
    {
        if ($lineIds === []) {
            return [];
        }

        $lines = DB::table('purchase_order_items')->whereIn('purchase_requisition_item_id', $lineIds)->whereNull('deleted_at')
            ->when($exceptOrderId !== null, fn ($q) => $q->where('purchase_order_id', '<>', $exceptOrderId))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['purchase_requisition_item_id as line', 'purchase_order_id', 'base_quantity']);

        if ($lines->isEmpty()) {
            return [];
        }

        // Which of those orders are cancelled, and which approved. A line counts **unless its order is seen to be cancelled**: inside a transaction this plain read
        // is the snapshot from before a competing order committed, so an order missing from it must be counted, not skipped.
        $orders = DB::table('purchase_orders')->whereIn('id', $lines->pluck('purchase_order_id')->unique()->all())->get(['id', 'state', 'approval_status', 'deleted_at'])->keyBy('id');
        $held = [];

        foreach ($lines as $row) {
            $order = $orders[$row->purchase_order_id] ?? null;

            if ($order !== null && ($order->state === 'cancelled' || $order->deleted_at !== null)) {
                continue;   // a cancelled order holds nothing
            }

            $line = (int) $row->line;
            $held[$line] ??= ['approved' => '0.000', 'waiting' => '0.000'];
            $kind = ($order->approval_status ?? null) === 'approved' ? 'approved' : 'waiting';
            $held[$line][$kind] = bcadd($held[$line][$kind], (string) $row->base_quantity, 3);
        }

        return $held;
    }

    /**
     * Lines still to be ordered: approved, open requisitions at the given branches, each line with what is open (base units). Oldest need first. The purchase
     * order form offers these, the register lists them.
     *
     * @param  list<int>  $locationIds  branches to look at (the caller passes only the ones the person works in)
     * @param  list<int>|null  $itemIds
     * @return list<array{id: int, requisition_id: int, requisition_number: string, needed_by: string, priority: string, location_id: int, item_id: int, item_name: string, unit_id: int, quantity: string, base_quantity: string, estimated_rate: string|null, ordered: string, open: string}>
     */
    public function openLines(int $companyId, array $locationIds, ?array $itemIds = null): array
    {
        if ($locationIds === []) {
            return [];
        }

        $rows = DB::table('purchase_requisition_items as ri')->join('purchase_requisitions as r', 'r.id', '=', 'ri.purchase_requisition_id')
            ->where('r.company_id', $companyId)->whereIn('r.location_id', $locationIds)->where('r.approval_status', 'approved')->where('r.state', 'open')
            ->whereNull('r.deleted_at')->whereNull('ri.deleted_at')
            ->when($itemIds !== null, fn ($q) => $q->whereIn('ri.item_id', $itemIds ?? []))
            ->orderBy('r.needed_by')->orderBy('r.id')->orderBy('ri.line_no')
            ->get(['ri.id', 'ri.purchase_requisition_id', 'r.requisition_number', 'r.needed_by', 'r.priority', 'r.location_id', 'ri.item_id', 'ri.item_name', 'ri.unit_id', 'ri.quantity', 'ri.base_quantity', 'ri.estimated_rate']);

        $held = $this->onOrders($rows->pluck('id')->map(fn ($id) => (int) $id)->all());
        $open = [];

        foreach ($rows as $row) {
            $ordered = bcadd($held[(int) $row->id]['approved'] ?? '0', $held[(int) $row->id]['waiting'] ?? '0', 3);
            $left = self::openOf((string) $row->base_quantity, $ordered);

            if (bccomp($left, '0', 3) > 0) {
                $open[] = [
                    'id' => (int) $row->id, 'requisition_id' => (int) $row->purchase_requisition_id, 'requisition_number' => (string) $row->requisition_number,
                    'needed_by' => substr((string) $row->needed_by, 0, 10), 'priority' => (string) $row->priority, 'location_id' => (int) $row->location_id,
                    'item_id' => (int) $row->item_id, 'item_name' => (string) $row->item_name, 'unit_id' => (int) $row->unit_id, 'quantity' => bcadd((string) $row->quantity, '0', 3),
                    'base_quantity' => bcadd((string) $row->base_quantity, '0', 3), 'estimated_rate' => $row->estimated_rate === null ? null : (string) $row->estimated_rate,
                    'ordered' => $ordered, 'open' => $left,
                ];
            }
        }

        return $open;
    }

    /**
     * What has been asked for and not ordered yet, per item and branch: lines of requisitions that are **waiting for approval** or **approved and open** (a draft asks
     * for nothing yet). The reorder list shows it beside its suggestion, and a requisition made from a suggestion asks only for the rest.
     *
     * @param  list<int>  $locationIds
     * @param  list<int>|null  $itemIds
     * @return array<int, array<int, string>> item id => branch id => base quantity
     */
    public function requested(int $companyId, array $locationIds, ?array $itemIds = null): array
    {
        if ($locationIds === []) {
            return [];
        }

        $rows = DB::table('purchase_requisition_items as ri')->join('purchase_requisitions as r', 'r.id', '=', 'ri.purchase_requisition_id')
            ->where('r.company_id', $companyId)->whereIn('r.location_id', $locationIds)->where('r.state', 'open')->whereIn('r.approval_status', ['pending', 'approved'])
            ->whereNull('r.deleted_at')->whereNull('ri.deleted_at')
            ->when($itemIds !== null, fn ($q) => $q->whereIn('ri.item_id', $itemIds ?? []))
            ->get(['ri.id', 'r.location_id', 'ri.item_id', 'ri.base_quantity']);

        $held = $this->onOrders($rows->pluck('id')->map(fn ($id) => (int) $id)->all());
        $requested = [];

        foreach ($rows as $row) {
            $ordered = bcadd($held[(int) $row->id]['approved'] ?? '0', $held[(int) $row->id]['waiting'] ?? '0', 3);
            $left = self::openOf((string) $row->base_quantity, $ordered);
            $was = $requested[(int) $row->item_id][(int) $row->location_id] ?? '0.000';
            $requested[(int) $row->item_id][(int) $row->location_id] = bcadd($was, $left, 3);
        }

        return $requested;
    }

    /** Requested less ordered, never below zero (an order may legitimately take more than was asked for: the excess is simply not "open"). */
    public static function openOf(string $requested, string $ordered): string
    {
        $left = bcsub($requested, $ordered, 3);

        return bccomp($left, '0', 3) > 0 ? $left : '0.000';
    }
}
