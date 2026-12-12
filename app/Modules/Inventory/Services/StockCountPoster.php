<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountLine;
use App\Modules\Masters\Models\Item;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Posts the difference of an **approved** stock count to the stock ledger — **exactly once, however many times it is asked for** (the approval listener,
 * `stock:post-counts`, the "Post now" button).
 *
 * Inside one transaction the count's row is locked and `posted_at` is checked again, so a second caller finds it done; StockService posts each line once
 * (`countDifference`, keyed on the count and the line) and the ledger's unique key is the backstop. A line with stock found is an adjustment in at its
 * cost; a shortage is an adjustment out at the pool's average. A failure (say a shortage bigger than what is on hand now, because stock was issued after
 * the count began) rolls everything back, is written on the count (`post_error`) where somebody sees it, and is retried. Once posted, the count's pools
 * are free to be counted again.
 */
final class StockCountPoster
{
    public function __construct(private readonly StockService $stock) {}

    /** Post the count's difference. Returns false when there was nothing to do (not approved, cancelled, or already posted). */
    public function post(StockCount|int $count): bool
    {
        $id = $count instanceof StockCount ? (int) $count->getKey() : $count;

        $current = StockCount::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($id)->first(['id', 'approval_status', 'state', 'posted_at']);

        if ($current === null || ! $current->isApproved() || ! $current->isOpen() || $current->posted_at !== null) {
            return false;
        }

        try {
            return DB::transaction(fn () => $this->make($id), 3);
        } catch (Throwable $e) {
            StockCount::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($id)->update(['post_attempted_at' => now(), 'post_error' => Str::limit(class_basename($e).': '.$e->getMessage(), 480, '…')]);

            throw $e;
        }
    }

    private function make(int $id): bool
    {
        $count = StockCount::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($id)->lockForUpdate()->firstOrFail();

        if ($count->posted_at !== null || ! $count->isApproved() || ! $count->isOpen()) {
            return false;   // another caller got there first
        }

        $lines = StockCountLine::withoutGlobalScopes(Tenancy::SCOPES)->where('stock_count_id', $id)->whereNotNull('counted_quantity')
            ->whereColumn('counted_quantity', '<>', 'book_quantity')->orderBy('id')->get();

        foreach ($lines as $line) {
            $item = Item::withoutGlobalScopes(Tenancy::SCOPES)->findOrFail($line->item_id);
            $batch = $line->batch_id === null ? null : Batch::withoutGlobalScopes(Tenancy::SCOPES)->findOrFail($line->batch_id);
            $difference = bcsub((string) $line->counted_quantity, (string) $line->book_quantity, 3);
            $reason = "Stock count {$count->count_number}: counted ".$this->plain((string) $line->counted_quantity).', the books said '.$this->plain((string) $line->book_quantity);

            $this->stock->countDifference($item, (int) $count->location_id, $difference, $line->unit_cost === null ? null : (string) $line->unit_cost, $batch,
                (int) $count->getKey(), (int) $line->getKey(), $reason);
        }

        $count->forceFill(['posted_at' => now(), 'post_attempted_at' => now(), 'post_error' => null])->save();
        DB::table('stock_count_lines')->where('stock_count_id', $id)->update(['open_flag' => null]);

        return true;
    }

    private function plain(string $quantity): string
    {
        return rtrim(rtrim($quantity, '0'), '.') ?: '0';
    }
}
