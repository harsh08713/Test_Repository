<?php

namespace App\Modules\InstalledBase;

use App\Modules\InstalledBase\Console\ExpireUpgradeOffers;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\InstalledBase\Models\UpgradeOfferBuyback;
use App\Modules\InstalledBase\Models\UpgradeOfferItem;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Installed base, upgrade offers and buyback (HC2): the machines at customers' sites, offers of new machines against the buyback of old ones. */
class InstalledBaseServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'installed_machine' => InstalledMachine::class,
            'upgrade_offer' => UpgradeOffer::class,
            'upgrade_offer_item' => UpgradeOfferItem::class,
            'upgrade_offer_buyback' => UpgradeOfferBuyback::class,
        ]);

        if ($this->app->runningInConsole()) {
            $this->commands([ExpireUpgradeOffers::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            // once a day, just after midnight: a sent offer past its valid-until date with no answer expires and frees its machines
            $schedule->command('installed-base:expire-offers')->dailyAt('00:40')->withoutOverlapping();
        });

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
