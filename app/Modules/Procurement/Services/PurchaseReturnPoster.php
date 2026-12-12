<?php

namespace App\Modules\Procurement\Services;

use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Masters\Models\Item;
use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Takes the accepted goods of an **approved** purchase return out of stock — **exactly once, however many times it is asked for** (the same shape as GrnPoster).
 *
 * Asked for when the return is approved (the DocumentApproved listener), by the retry command `procurement:post-returns`, and from the return's page. Inside a
 * transaction the return's row is locked and `posted_at` checked again; `unique(company, 'purchase_return', return, line, 'purchase_return')` on the stock
 * ledger is the backstop. **All or nothing**: if one line cannot leave (the goods were used meanwhile), nothing leaves, the reason is written on the return
 * (`post_error`) and it is tried again later. Goods leave at the pool's average cost, as every outflow does; the supplier is debited at the receipt's cost.
 * Lines rejected at the receipt were never in stock and move nothing.
 */
final class PurchaseReturnPoster
{
    public function __construct(private readonly StockService $stock) {}

    /** Post the return's stock. Returns false when there was nothing to do (not approved, or already posted). */
    public function post(PurchaseReturn|int $return): bool
    {
        $id = $return instanceof PurchaseReturn ? (int) $return->getKey() : $return;

        $current = PurchaseReturn::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($id)->first(['id', 'approval_status', 'posted_at']);

        if ($current === null || ! $current->isApproved() || $current->posted_at !== null) {
            return false;
        }

        try {
            return DB::transaction(fn () => $this->make($id), 3);
        } catch (Throwable $e) {
            PurchaseReturn::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($id)->update(['post_attempted_at' => now(), 'post_error' => Str::limit(class_basename($e).': '.$e->getMessage(), 480, '…')]);

            throw $e;
        }
    }

    private function make(int $id): bool
    {
        $return = PurchaseReturn::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($id)->lockForUpdate()->firstOrFail();

        if ($return->posted_at !== null || ! $return->isApproved()) {
            return false;   // another caller got there first
        }

        foreach ($return->items()->withoutGlobalScopes(Tenancy::SCOPES)->get() as $line) {
            if (! $line->leavesStock()) {
                continue;
            }

            $item = Item::withoutGlobalScopes(Tenancy::SCOPES)->findOrFail($line->item_id);
            $batch = $line->batch_id === null ? null : Batch::withoutGlobalScopes(Tenancy::SCOPES)->findOrFail($line->batch_id);

            $this->stock->returnToSupplier($item, (int) $return->location_id, (string) $line->base_quantity, $batch, (int) $return->getKey(), (int) $line->getKey());
        }

        $return->forceFill(['posted_at' => now(), 'post_attempted_at' => now(), 'post_error' => null])->save();

        return true;
    }
}
