<?php

namespace App\Modules\Commission;

use App\Modules\Commission\Models\CommissionPlan;
use App\Modules\Commission\Models\CommissionPlanVersion;
use App\Modules\Commission\Models\CommissionRule;
use App\Modules\Commission\Models\CommissionRun;
use App\Modules\Commission\Models\CommissionRunLine;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Incentives and commission (C1, brief §6.11): versioned schemes, runs calculated from issued invoices and approved returns, approved by somebody else, each person's own statement. */
class CommissionServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'commission_plan' => CommissionPlan::class,
            'commission_plan_version' => CommissionPlanVersion::class,
            'commission_rule' => CommissionRule::class,
            'commission_run' => CommissionRun::class,
            'commission_run_line' => CommissionRunLine::class,
        ]);

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
