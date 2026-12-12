<?php

namespace App\Modules\Portal;

use App\Modules\Portal\Models\PortalEvent;
use App\Modules\Portal\Models\PortalUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** The customer portal (brief §6.8): a customer's people sign in to see their quotations, orders, invoices and tickets — see docs/customer-portal.md. */
class PortalServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'portal_user' => PortalUser::class,
            'portal_event' => PortalEvent::class,
        ]);

        // Limits per signed-in customer (an office shares one address), each with its own count: a bare `throttle:N,M` keys every route on the
        // address alone, so a few preference clicks would have used up the password limit.
        $who = fn (Request $request): string => (string) (Auth::guard('portal')->id() ?? $request->ip());
        RateLimiter::for('portal-write', fn (Request $request) => Limit::perMinute(20)->by('portal-write|'.$who($request)));
        RateLimiter::for('portal-download', fn (Request $request) => Limit::perMinute(30)->by('portal-download|'.$who($request)));
        RateLimiter::for('portal-password', fn (Request $request) => Limit::perMinute(5)->by('portal-password|'.$who($request)));

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
