<?php

namespace App\Modules\Portal\Http\Middleware;

use App\Modules\Portal\Models\PortalUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** The sign-in, invitation and reset pages: a customer who is already signed in to the portal goes to their home page instead. Staff sessions are not looked at. */
class PortalGuest
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard('portal')->user() instanceof PortalUser) {
            return redirect()->route('portal.home');
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
