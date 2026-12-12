<?php

namespace App\Modules\Accounting\Console;

use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\VoucherPoster;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/** The retry for an approved voucher that could not be posted at the time (a lock, a frozen account, a lost connection); each voucher is posted once however often this runs. */
class PostVouchersCommand extends Command
{
    protected $signature = 'accounts:post-vouchers';

    protected $description = 'Post approved vouchers that have not reached the books yet';

    public function handle(VoucherPoster $poster): int
    {
        $done = 0;
        $failed = 0;

        $ids = Voucher::withoutGlobalScopes(Tenancy::SCOPES)->where('approval_status', 'approved')->whereNull('posted_at')->whereNull('cancelled_at')->orderBy('id')->limit(500)->pluck('id');

        foreach ($ids as $id) {
            try {
                $poster->post((int) $id) && $done++;
            } catch (Throwable) {
                $failed++;   // the reason is on the voucher
            }
        }

        $this->info("Vouchers posted: {$done}");
        $failed > 0 && $this->warn("Vouchers that still could not be posted (see the reason on each): {$failed}");

        return self::SUCCESS;   // a voucher waiting for a lock to be lifted is not a failure of the run
    }
}
