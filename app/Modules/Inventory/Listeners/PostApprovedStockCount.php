<?php

namespace App\Modules\Inventory\Listeners;

use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Services\StockCountPoster;
use App\Modules\Shared\Events\DocumentApproved;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * When a stock count is approved (DocumentApproved, fired after the approval has been committed): post its difference to the stock ledger.
 *
 * A failure cannot undo the approval and is not lost: it is written on the count (`post_error`) and retried by `stock:post-counts`; the poster is safe
 * to ask any number of times, so a replayed event posts nothing twice.
 */
class PostApprovedStockCount
{
    public function __construct(private readonly StockCountPoster $poster) {}

    public function handle(DocumentApproved $event): void
    {
        if (! $event->document instanceof StockCount) {
            return;
        }

        try {
            $this->poster->post($event->document);
        } catch (Throwable $e) {
            Log::error('The difference of an approved stock count could not be posted; it will be retried.', ['stock_count' => $event->document->getKey(), 'error' => $e->getMessage()]);
        }
    }
}
