<?php

namespace App\Modules\Accounting\Listeners;

use App\Modules\Accounting\Services\BillBook;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Shared\Events\DocumentApproved;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * When a sales return (credit note) is approved (DocumentApproved, after the approval is committed): set it against its invoice's bill. A failure never undoes
 * the approval; `accounts:sync-bills` applies whatever was missed, and BillBook applies a return once however often it is asked.
 */
class ApplyApprovedReturn
{
    public function __construct(private readonly BillBook $bills) {}

    public function handle(DocumentApproved $event): void
    {
        if (! $event->document instanceof SalesReturn) {
            return;
        }

        try {
            $this->bills->applyReturn((int) $event->document->getKey());
        } catch (Throwable $e) {
            Log::warning('An approved sales return could not be set against its invoice’s bill; the sweep will try again.', ['return' => $event->document->getKey(), 'error' => $e->getMessage()]);
        }
    }
}
