<?php

namespace App\Modules\Inventory;

use App\Modules\Inventory\Console\ExpiryWatchCommand;
use App\Modules\Inventory\Console\PostStockCountsCommand;
use App\Modules\Inventory\Console\RebuildBalancesCommand;
use App\Modules\Inventory\Listeners\PostApprovedStockCount;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountLine;
use App\Modules\Shared\Events\DocumentApproved;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Inventory (Loss Intelligence L3, stock counts I1): the stock ledger and balances, batches, expiry watch, manual stock entries, stock counts. */
class InventoryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap(['batch' => Batch::class, 'stock_count' => StockCount::class, 'stock_count_line' => StockCountLine::class]);

        // An approved stock count posts its difference to the stock ledger (once).
        Event::listen(DocumentApproved::class, PostApprovedStockCount::class);

        if ($this->app->runningInConsole()) {
            $this->commands([ExpiryWatchCommand::class, RebuildBalancesCommand::class, PostStockCountsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            // Each warning is also claimed atomically, so two runs can never tell anybody twice.
            $schedule->command('stock:expiry-watch')->dailyAt('06:30')->withoutOverlapping();
            // The retry for an approved count whose difference could not be posted at the time; each count is posted once however often it runs.
            $schedule->command('stock:post-counts')->everyFifteenMinutes()->withoutOverlapping();
        });

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
