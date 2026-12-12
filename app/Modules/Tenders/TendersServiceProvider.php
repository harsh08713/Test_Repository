<?php

namespace App\Modules\Tenders;

use App\Modules\Tenders\Models\Tender;
use App\Modules\Tenders\Models\TenderItem;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Tenders (HC1): bids to government and private hospitals — the register, the bid and its approval, the papers, the EMD, the results and the award. */
class TendersServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'tender' => Tender::class,
            'tender_item' => TenderItem::class,
        ]);

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
