<?php

namespace App\Modules\Procurement\Listeners;

use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Procurement\Services\PurchaseReturnPoster;
use App\Modules\Shared\Events\DocumentApproved;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * When a purchase return is approved (after the approval has committed): take its accepted goods out of stock. A failure cannot undo the approval and is not
 * lost: it is written on the return (`post_error`) and retried by `procurement:post-returns`; the poster is safe to ask any number of times.
 */
class PostApprovedPurchaseReturn
{
    public function __construct(private readonly PurchaseReturnPoster $poster) {}

    public function handle(DocumentApproved $event): void
    {
        if (! $event->document instanceof PurchaseReturn) {
            return;
        }

        try {
            $this->poster->post($event->document);
        } catch (Throwable $e) {
            Log::error('The stock for an approved purchase return could not be taken out; it will be retried.', ['purchase_return' => $event->document->getKey(), 'error' => $e->getMessage()]);
        }
    }
}
