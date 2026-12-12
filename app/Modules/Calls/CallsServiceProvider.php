<?php

namespace App\Modules\Calls;

use App\Modules\Calls\Console\SweepMissedCalls;
use App\Modules\Calls\Http\Livewire\LeadCallsPanel;
use App\Modules\Calls\Models\CallCheck;
use App\Modules\Calls\Models\CallReview;
use App\Modules\Calls\Models\CallReviewLine;
use App\Modules\Calls\Models\PhoneCall;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

/** Calls (CL1): the calls people make and take, the call-back list for missed calls, the call dashboard, recordings and quality reviews. */
class CallsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'phone_call' => PhoneCall::class,
            'call_check' => CallCheck::class,
            'call_review' => CallReview::class,
            'call_review_line' => CallReviewLine::class,
        ]);

        Livewire::component('calls.lead-panel', LeadCallsPanel::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SweepMissedCalls::class]);
        }

        // Missed calls: every five minutes, never two runs at once (each notice is also claimed by a conditional update).
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('calls:missed')->everyFiveMinutes()->withoutOverlapping();
        });

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
