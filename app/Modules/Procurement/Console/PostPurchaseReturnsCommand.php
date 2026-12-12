<?php

namespace App\Modules\Procurement\Console;

use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Procurement\Services\PurchaseReturnPoster;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/** The retry for an approved purchase return whose goods could not be taken out of stock at the time; each return is posted once however often this runs. */
class PostPurchaseReturnsCommand extends Command
{
    protected $signature = 'procurement:post-returns';

    protected $description = 'Take the goods of approved purchase returns that have not been posted yet out of stock';

    public function handle(PurchaseReturnPoster $poster): int
    {
        $done = 0;
        $failed = 0;

        $ids = PurchaseReturn::withoutGlobalScopes(Tenancy::SCOPES)->where('approval_status', 'approved')->whereNull('posted_at')->orderBy('id')->limit(200)->pluck('id');

        foreach ($ids as $id) {
            try {
                $poster->post((int) $id) && $done++;
            } catch (Throwable) {
                $failed++;   // the reason is on the return
            }
        }

        $this->info("Purchase returns posted: {$done}");
        $failed > 0 && $this->warn("Purchase returns that still could not be posted: {$failed}");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
