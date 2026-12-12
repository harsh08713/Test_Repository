<?php

namespace App\Modules\Portal\Http\Controllers;

use App\Modules\Portal\Http\Middleware\PortalAuthenticate;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Services\PortalAccess;
use App\Modules\Portal\Services\PortalAccountService;
use App\Modules\Portal\Services\PortalLog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Signing in to and out of the customer portal. Uses the `portal` guard only — a staff session in the same browser is neither used nor ended. Five wrong
 * attempts for an address from one place wait a minute; the answer never says whether an address has an account.
 */
class PortalAuthController
{
    public function show(): View
    {
        return view('portal.login');
    }

    public function login(Request $request, PortalAccountService $accounts, PortalAccess $access): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:150'], 'password' => ['required', 'string', 'max:200']]);
        $email = Str::lower(trim((string) $data['email']));
        $key = 'portal-login|'.$email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['email' => 'Too many sign-in attempts. Try again in '.RateLimiter::availableIn($key).' seconds.'])->onlyInput('email');
        }

        $guard = Auth::guard('portal');

        if (! $guard->attempt(['email' => $email, 'password' => (string) $data['password'], 'state' => 'active'])) {
            RateLimiter::hit($key, 60);
            $accounts->refused($email, 'Wrong password, or the account is not active');

            return back()->withErrors(['email' => 'These details do not match an active portal account.'])->onlyInput('email');
        }

        /** @var PortalUser $account */
        $account = $guard->user();
        $problem = $access->problem($account);

        if ($problem !== null) {
            $guard->logout();
            $accounts->refused($email, $problem);

            return back()->withErrors(['email' => $problem])->onlyInput('email');
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $accounts->signedIn($account);

        $intended = $request->session()->pull(PortalAuthenticate::INTENDED);

        return redirect()->to(is_string($intended) && str_starts_with($intended, route('portal.home')) ? $intended : route('portal.home'));
    }

    public function logout(Request $request, PortalLog $log): RedirectResponse
    {
        $account = $request->user('portal');

        if ($account instanceof PortalUser) {
            $log->record($account, 'signed_out');
        }

        Auth::guard('portal')->logout();
        $request->session()->regenerateToken();

        return redirect()->route('portal.login')->with('status', 'You have signed out.');
    }
}
