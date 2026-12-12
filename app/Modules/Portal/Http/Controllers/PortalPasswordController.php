<?php

namespace App\Modules\Portal\Http\Controllers;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Portal\Services\PortalAccess;
use App\Modules\Portal\Services\PortalAccountService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The links a customer's person receives by e-mail: an **invitation** (choose a password, which opens the account) and a **reset** (choose a new one). A link
 * that has run out or was used already says so and nothing else. Asking for a reset answers the same whether or not the address has an account.
 */
class PortalPasswordController
{
    public function invitation(string $token, PortalAccountService $accounts): View
    {
        return view('portal.password', ['purpose' => 'invite', 'token' => $token, 'account' => $accounts->forToken($token, 'invite')]);
    }

    public function accept(Request $request, string $token, PortalAccountService $accounts, PortalAccess $access): RedirectResponse
    {
        return $this->choose($request, $token, 'invite', $accounts, $access);
    }

    public function forgot(): View
    {
        return view('portal.forgot');
    }

    public function sendReset(Request $request, PortalAccountService $accounts): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:150']]);
        $accounts->requestReset((string) $data['email']);

        return redirect()->route('portal.login')->with('status', 'If a portal account uses that address, we have e-mailed it a link to choose a new password. The link works for an hour.');
    }

    public function reset(string $token, PortalAccountService $accounts): View
    {
        return view('portal.password', ['purpose' => 'reset', 'token' => $token, 'account' => $accounts->forToken($token, 'reset')]);
    }

    public function saveReset(Request $request, string $token, PortalAccountService $accounts, PortalAccess $access): RedirectResponse
    {
        return $this->choose($request, $token, 'reset', $accounts, $access);
    }

    private function choose(Request $request, string $token, string $purpose, PortalAccountService $accounts, PortalAccess $access): RedirectResponse
    {
        try {
            $account = $accounts->setPassword($token, $purpose, $request->only('password', 'password_confirmation'));
        } catch (FieldRuleException $e) {
            return back()->withErrors(['password' => $e->getMessage()]);
        }

        $problem = $access->problem($account);

        if ($problem !== null) {
            return redirect()->route('portal.login')->withErrors(['email' => $problem]);
        }

        Auth::guard('portal')->login($account);
        $request->session()->regenerate();
        $accounts->signedIn($account);

        return redirect()->route('portal.home')->with('status', $purpose === 'invite' ? 'Welcome! Your portal account is ready.' : 'Your new password is set.');
    }
}
