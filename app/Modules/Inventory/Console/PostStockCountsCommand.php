<?php

namespace App\Modules\Inventory\Console;

use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Services\StockCountPoster;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/** The retry for an approved stock count whose difference could not be posted at the time; the poster posts each count once however often this runs. */
class PostStockCountsCommand extends Command
{
    protected $signature = 'stock:post-counts';

    protected $description = 'Post the difference of approved stock counts that have not been posted yet';

    public function handle(StockCountPoster $poster): int
    {
        $done = 0;
        $failed = 0;

        $ids = StockCount::withoutGlobalScopes(Tenancy::SCOPES)->where('approval_status', 'approved')->where('state', 'open')->whereNull('posted_at')->orderBy('id')->limit(200)->pluck('id');

        foreach ($ids as $id) {
            try {
                $poster->post((int) $id) && $done++;
            } catch (Throwable) {
                $failed++;   // the reason is on the count
            }
        }

        $this->info("Stock counts posted: {$done}");
        $failed > 0 && $this->warn("Stock counts that still could not be posted: {$failed}");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
