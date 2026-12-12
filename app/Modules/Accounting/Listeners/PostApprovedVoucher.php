<?php

namespace App\Modules\Accounting\Listeners;

use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\VoucherPoster;
use App\Modules\Shared\Events\DocumentApproved;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * When a voucher is approved (DocumentApproved, fired after the approval has been committed): post it to the books.
 *
 * A failure cannot undo the approval and is not lost: it is written on the voucher (`post_error`) and retried by `accounts:post-vouchers`; the poster is safe
 * to ask any number of times, so a replayed event posts nothing twice.
 */
class PostApprovedVoucher
{
    public function __construct(private readonly VoucherPoster $poster) {}

    public function handle(DocumentApproved $event): void
    {
        if (! $event->document instanceof Voucher) {
            return;
        }

        try {
            $this->poster->post($event->document);
        } catch (Throwable $e) {
            Log::warning('An approved voucher could not be posted to the books; the reason is on the voucher and it will be retried.', ['voucher' => $event->document->getKey(), 'error' => $e->getMessage()]);
        }
    }
}
