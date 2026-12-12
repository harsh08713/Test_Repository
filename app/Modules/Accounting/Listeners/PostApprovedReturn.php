<?php

namespace App\Modules\Accounting\Listeners;

use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Shared\Events\DocumentApproved;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * When a sales return (credit note) is approved (DocumentApproved, after the approval is committed): post it to the books as a credit note voucher, if the
 * company posts sales automatically (A3a). A failure never undoes the approval; `accounts:auto-post` posts whatever was missed, once.
 */
class PostApprovedReturn
{
    public function __construct(private readonly SalesPosting $posting) {}

    public function handle(DocumentApproved $event): void
    {
        if (! $event->document instanceof SalesReturn) {
            return;
        }

        try {
            $this->posting->postReturn((int) $event->document->getKey());
        } catch (Throwable $e) {
            Log::warning('An approved sales return could not be put in the books now; accounts:auto-post will try again.', ['return' => $event->document->getKey(), 'error' => $e->getMessage()]);
        }
    }
}
