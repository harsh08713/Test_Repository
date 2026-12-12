<?php

namespace App\Modules\Portal\Http\Controllers;

use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Services\PortalAccountService;
use App\Modules\Portal\Services\PortalPreferences;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The customer's own account page: who they are signed in as, their contact preferences (`PortalPreferences`) and their password. */
class PortalAccountController
{
    public function show(Request $request, PortalPreferences $preferences): View
    {
        $account = $this->account($request);

        return view('portal.account', [
            'account' => $account,
            'customer' => $account->customer()->value('name'),
            'preferences' => $preferences->current($account),
        ]);
    }

    public function preference(Request $request, PortalPreferences $preferences): RedirectResponse
    {
        $account = $this->account($request);

        try {
            $preferences->set($account, (string) $request->input('channel', ''), (string) $request->input('status', ''));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return redirect()->route('portal.account')->with('status', 'Your preference is saved.');
    }

    public function password(Request $request, PortalAccountService $accounts): RedirectResponse
    {
        $account = $this->account($request);

        try {
            $accounts->changePassword($account, $request->only('current_password', 'password', 'password_confirmation'));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        $request->session()->regenerate();

        return redirect()->route('portal.account')->with('status', 'Your password is changed.');
    }

    private function account(Request $request): PortalUser
    {
        $account = $request->user('portal');
        abort_unless($account instanceof PortalUser, 403);

        return $account;
    }
}
