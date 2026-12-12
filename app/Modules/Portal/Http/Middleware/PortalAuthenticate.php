<?php

namespace App\Modules\Portal\Http\Middleware;

use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Services\PortalAccess;
use App\Modules\Shared\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * The gate of every signed-in portal page. It asks the `portal` guard — never the staff one — and, on **every** request, whether the account may still use the
 * portal (`PortalAccess::problem`: revoked, the customer closed, the portal switched off…), so revoking access ends a session on its next click. Then the
 * portal person becomes the request's user (`Auth::shouldUse`) and the request runs inside **the account's own company** — with no staff user, the tenant
 * scopes see that company only, and every page narrows further to the customer ledger through `PortalAccess`.
 */
class PortalAuthenticate
{
    public const INTENDED = 'portal.intended';

    public function __construct(private readonly TenantContext $tenant, private readonly PortalAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('portal');
        $account = $guard->user();

        if (! $account instanceof PortalUser) {
            if ($request->isMethod('GET') && ! $request->expectsJson()) {
                $request->session()->put(self::INTENDED, $request->fullUrl());
            }

            return redirect()->route('portal.login');
        }

        // read the account again: a guard may hold an older copy (a long-lived worker), and revoking must work at once
        $fresh = PortalUser::query()->find($account->getKey());
        $problem = $fresh === null ? 'Your access to the portal has been withdrawn.' : $this->access->problem($fresh);

        if ($fresh === null || $problem !== null) {
            $guard->logout();
            $request->session()->regenerateToken();

            return redirect()->route('portal.login')->withErrors(['email' => $problem]);
        }

        $guard->setUser($fresh);

        // for this request only: put the staff default back afterwards, so nothing that runs later in the same process (a test, a worker) is the customer
        $previous = Auth::getDefaultDriver();
        Auth::shouldUse('portal');

        try {
            $response = $this->tenant->withCompany((int) $account->company_id, fn () => $next($request));
        } finally {
            Auth::shouldUse($previous);
        }

        // a portal page is about one customer's documents: never kept by a browser or a proxy
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
