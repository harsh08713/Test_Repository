<?php

namespace App\Modules\JobWork;

use App\Modules\JobWork\Models\JobWorkEntry;
use App\Modules\JobWork\Models\JobWorkEntryLine;
use App\Modules\JobWork\Models\JobWorkLine;
use App\Modules\JobWork\Models\JobWorkOrder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Sub-contracting / job work (J1): material sent to an outside processor on a delivery challan, followed while it is away, and the processed goods received back at their full cost. */
class JobWorkServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'job_work_order' => JobWorkOrder::class,
            'job_work_line' => JobWorkLine::class,
            'job_work_entry' => JobWorkEntry::class,
            'job_work_entry_line' => JobWorkEntryLine::class,
        ]);

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
