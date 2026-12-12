<?php

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\CRM\Models\Deal;
use App\Modules\Marketing\Enums\Channel;
use App\Modules\Marketing\Services\ConsentService;
use App\Modules\Marketing\Services\ContactNormalizer;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Portal\Http\Livewire\PortalAccountList;
use App\Modules\Portal\Http\Livewire\PortalAccountShow;
use App\Modules\Portal\Models\PortalEvent;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Notifications\PortalActivityNotice;
use App\Modules\Portal\Notifications\PortalLink;
use App\Modules\Portal\Services\PortalAccountService;
use App\Modules\Sales\Enums\QuotationState;
use App\Modules\Sales\Http\Livewire\Quotations\QuotationShow;
use App\Modules\Sales\Models\Quotation;
use App\Modules\Sales\Models\QuotationStateEntry;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\QuotationService;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use App\Modules\Support\Http\Livewire\TicketShow;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketCategory;
use App\Modules\Support\Models\TicketNote;
use App\Modules\Support\Services\TicketService;
use App\Modules\Workspace\Http\Livewire\Customer360Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * The customer portal (brief §6.8). Shree Ganesh Industries is a customer of the Ahmedabad branch; its buyer is invited to the portal. Patel Brothers is another
 * customer whose records must never show. The sales manager invites and revokes; a salesperson (BDE) owns the deals and quotations.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24', 'gstin' => gstinFor('24', 'ABCDE1234F')]);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);
    $this->mum = makeLocation($this->acme, 'MUM', ['state_code' => '27']);
    app(SettingsService::class)->set('portal.enabled', true, $this->acme->id);

    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->approver = makeUser(['Approver'], [$this->acme]);
    $this->customer = makeCustomer($this->acme, 'Shree Ganesh Industries', ['credit_limit' => '5000000', 'credit_days' => '30']);
    $this->other = makeCustomer($this->acme, 'Patel Brothers', ['credit_limit' => '5000000', 'credit_days' => '30']);

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->staff = function (User $user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };

    // an invitation through the real service; the link is caught from the e-mail
    $this->invite = function (array $over = [], ?User $by = null) {
        $by ??= $this->manager;
        ($this->staff)($by);

        return ($this->do)(fn () => app(PortalAccountService::class)->invite([
            'customer_ledger_id' => (string) $this->customer->id, 'location_id' => (string) $this->ahd->id, 'name' => 'Ravi Shah', 'email' => 'ravi@ganesh.example', 'mobile' => '9825012345', ...$over,
        ], $by)['account']);
    };
    $this->linkOf = function (PortalUser $account, string $purpose = 'invite'): string {
        $url = null;
        Notification::assertSentTo($account, PortalLink::class, function (PortalLink $n) use (&$url, $purpose) {
            if ($n->purpose === $purpose) {
                $url = $n->url;
            }

            return true;
        });

        return (string) $url;
    };
    $this->tokenOf = fn (string $url) => basename(parse_url($url, PHP_URL_PATH));

    // an active account, signed in to the portal guard (not the staff one)
    $this->active = function (array $over = []) {
        $account = ($this->invite)($over);
        $token = ($this->tokenOf)(($this->linkOf)($account));
        ($this->do)(fn () => app(PortalAccountService::class)->setPassword($token, 'invite', ['password' => 'Portal-Pass-2026', 'password_confirmation' => 'Portal-Pass-2026']));

        return $account->fresh();
    };
    $this->portalAs = function (PortalUser $account) {
        Auth::forgetGuards();
        Auth::guard('portal')->setUser($account);
        app(TenantContext::class)->flush();

        return $account;
    };

    // documents: an approved deal for a customer, a sent quotation, an approved order (which makes its invoice)
    $this->bolt = makeUsableItem($this->acme);
    makeStandardRate($this->acme, $this->bolt, $this->ahd, '125.50');
    $this->deal = function (?Ledger $customer = null) {
        $deal = makeDeal($this->acme, $this->bde, makeLead($this->acme, $this->bde, $this->ahd, [], [lineRow($this->bolt, '10', '')]), ['customer_ledger_id' => (string) ($customer ?? $this->customer)->id]);

        return approveDocument($this->acme, $deal, $this->bde, $this->approver);
    };
    $this->sentQuotation = fn (?Deal $deal = null) => makeQuotation($this->acme, $this->bde, $deal ?? ($this->deal)(), [], null, 'sent', $this->approver);
});

afterEach(function () {
    Carbon::setTestNow();
    Auth::forgetGuards();
});

// ---- inviting and setting up ----------------------------------------------------------------------------------------------------------------------------

it('invites one of a customer’s people with a link that is e-mailed, stored only as a hash, never shown to staff, and works once', function () {
    $account = ($this->invite)();

    expect($account->state)->toBe('invited')->and($account->password)->toBeNull()->and($account->customer_ledger_id)->toBe($this->customer->id)
        ->and($account->location_id)->toBe($this->ahd->id)->and($account->invited_by)->toBe($this->manager->id);

    $url = ($this->linkOf)($account);
    $token = ($this->tokenOf)($url);
    expect($url)->toContain('/portal/invitation/')->and(strlen($token))->toBe(48)
        ->and($account->fresh()->token_hash)->toBe(hash('sha256', $token))
        ->and(DB::table('portal_users')->where('id', $account->id)->value('token_hash'))->not->toBe($token);

    // the staff page never shows the link
    ($this->staff)($this->manager);
    ($this->do)(fn () => Livewire::test(PortalAccountShow::class, ['account' => $account->id])->assertOk()->assertSee('Invited')->assertDontSee($token));

    // a weak password is refused; a good one opens the account and signs the person in — to the portal only
    Auth::forgetGuards();
    $this->get("/portal/invitation/{$token}")->assertOk()->assertSee('Welcome, Ravi Shah');
    $this->post("/portal/invitation/{$token}", ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
    $this->post("/portal/invitation/{$token}", ['password' => 'Portal-Pass-2026', 'password_confirmation' => 'Portal-Pass-2026'])->assertRedirect(route('portal.home'));

    $account->refresh();
    expect($account->state)->toBe('active')->and($account->activated_at)->not->toBeNull()->and($account->token_hash)->toBeNull()
        ->and(Auth::guard('portal')->id())->toBe($account->id)->and(Auth::guard('web')->check())->toBeFalse();

    // used once: the same link no longer works
    Auth::guard('portal')->logout();
    Auth::forgetGuards();
    $this->get("/portal/invitation/{$token}")->assertOk()->assertSee('This link no longer works');
    $this->post("/portal/invitation/{$token}", ['password' => 'Another-Pass-2026', 'password_confirmation' => 'Another-Pass-2026'])->assertSessionHasErrors('password');

    expect(PortalEvent::withoutGlobalScopes(Tenancy::SCOPES)->where('portal_user_id', $account->id)->orderBy('id')->pluck('event')->all())->toBe(['invited', 'activated', 'signed_in'])
        ->and(DB::table('activity_log')->where('event', 'portal_invited')->where('subject_id', $account->id)->where('causer_id', $this->manager->id)->exists())->toBeTrue();
});

it('invites only for an approved customer, at a branch the inviter works in, one account per address, and only while the portal is open', function () {
    $errors = function (array $over, ?User $by = null) {
        try {
            ($this->invite)($over, $by);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    };

    $supplier = makeLedger($this->acme, makeUser(['Accounts User'], [$this->acme]), 'supplier', ['ledger' => ['name' => 'Bolt Traders']], true);
    expect($errors(['customer_ledger_id' => (string) $supplier->id]))->toBe(['customer_ledger_id'])
        ->and($errors(['email' => 'not-an-address']))->toBe(['email'])
        ->and($errors(['name' => 'R']))->toBe(['name']);

    // a manager of Ahmedabad only cannot put the account on Mumbai
    $ahdManager = makeUser(['Sales Manager'], [$this->acme], [$this->ahd]);
    expect($errors(['location_id' => (string) $this->mum->id], $ahdManager))->toBe(['location_id']);

    ($this->invite)();
    expect($errors(['email' => 'RAVI@ganesh.example']))->toBe(['email']);     // the same address, whatever its case

    // a salesperson may look but not invite
    ($this->staff)($this->bde);
    expect(fn () => ($this->do)(fn () => app(PortalAccountService::class)->invite(['customer_ledger_id' => (string) $this->customer->id, 'location_id' => (string) $this->ahd->id, 'name' => 'Asha', 'email' => 'asha@ganesh.example'], $this->bde)))
        ->toThrow(AuthorizationException::class);

    app(SettingsService::class)->set('portal.enabled', false, $this->acme->id);
    expect(fn () => ($this->invite)(['email' => 'asha@ganesh.example']))->toThrow(FieldRuleException::class);
});

// ---- signing in --------------------------------------------------------------------------------------------------------------------------------------------

it('signs in with the portal guard only: neither session opens the other side, wrong passwords are throttled and recorded', function () {
    $account = ($this->active)();
    Auth::forgetGuards();

    // a staff session is not a portal session, and a staff password is not a portal password
    ($this->staff)($this->manager);
    $this->get('/portal')->assertRedirect(route('portal.login'));
    Auth::forgetGuards();
    $this->post('/portal/login', ['email' => $this->manager->email, 'password' => 'password'])->assertSessionHasErrors('email');

    // five wrong attempts, then a wait — and each one is on the account's record
    foreach (range(1, 5) as $i) {
        $this->post('/portal/login', ['email' => 'ravi@ganesh.example', 'password' => 'Wrong-Pass-'.$i])->assertSessionHasErrors('email');
    }

    $this->post('/portal/login', ['email' => 'ravi@ganesh.example', 'password' => 'Portal-Pass-2026'])->assertSessionHasErrors(['email' => 'Too many sign-in attempts. Try again in 60 seconds.']);
    expect(PortalEvent::withoutGlobalScopes(Tenancy::SCOPES)->where('portal_user_id', $account->id)->where('event', 'sign_in_refused')->count())->toBe(5);

    RateLimiter::clear('portal-login|ravi@ganesh.example|127.0.0.1');
    $this->post('/portal/login', ['email' => 'Ravi@Ganesh.example', 'password' => 'Portal-Pass-2026'])->assertRedirect(route('portal.home'));
    expect(Auth::guard('portal')->id())->toBe($account->id)->and($account->fresh()->last_login_at)->not->toBeNull();

    // a portal session opens no staff page, and after a portal page the staff guard is the default again
    $this->get('/portal')->assertOk()->assertSee('Hello, Ravi Shah');
    expect(config('auth.defaults.guard'))->toBe('web');
    $this->get('/dashboard')->assertRedirect(route('login'));

    $this->post('/portal/logout')->assertRedirect(route('portal.login'));
    expect(Auth::guard('portal')->check())->toBeFalse();
});

it('ends a session at its next click once access is revoked, the customer is closed or the portal is switched off — and opening again forgets the password', function () {
    $account = ($this->active)();

    ($this->portalAs)($account);
    $this->get('/portal')->assertOk();

    ($this->staff)($this->manager);
    ($this->do)(fn () => app(PortalAccountService::class)->revoke($account, 'Left the customer’s company', $this->manager));
    expect($account->fresh()->state)->toBe('revoked');

    ($this->portalAs)($account);    // the guard still holds the old copy, as a long-lived worker would
    $this->get('/portal')->assertRedirect(route('portal.login'))->assertSessionHasErrors('email');
    expect(Auth::guard('portal')->check())->toBeFalse();
    $this->post('/portal/login', ['email' => 'ravi@ganesh.example', 'password' => 'Portal-Pass-2026'])->assertSessionHasErrors('email');

    // opening again: a fresh invitation, the old password forgotten
    Notification::fake();
    ($this->staff)($this->manager);
    $reopened = ($this->do)(fn () => app(PortalAccountService::class)->reopen($account->fresh(), $this->manager));
    expect($reopened['mailed'])->toBeTrue()->and($reopened['account']->state)->toBe('invited')->and($reopened['account']->password)->toBeNull();
    ($this->linkOf)($reopened['account']);

    // a customer switched off ends the session too; so does the portal being switched off
    $second = ($this->active)(['email' => 'asha@ganesh.example', 'name' => 'Asha Shah']);
    ($this->portalAs)($second);
    $this->get('/portal')->assertOk();
    DB::table('ledgers')->where('id', $this->customer->id)->update(['status' => 'inactive']);
    ($this->portalAs)($second);
    $this->get('/portal')->assertRedirect(route('portal.login'));
    DB::table('ledgers')->where('id', $this->customer->id)->update(['status' => 'active']);

    ($this->portalAs)($second);
    $this->get('/portal')->assertOk();
    app(SettingsService::class)->set('portal.enabled', false, $this->acme->id);
    ($this->portalAs)($second);
    $this->get('/portal')->assertRedirect(route('portal.login'));
});

it('answers a password reset the same for any address, and a reset link works once and for an hour', function () {
    $account = ($this->active)();
    Notification::fake();
    Auth::forgetGuards();

    $this->post('/portal/forgot', ['email' => 'nobody@nowhere.example'])->assertRedirect(route('portal.login'))->assertSessionHas('status');
    $said = session('status');
    $this->post('/portal/forgot', ['email' => 'ravi@ganesh.example'])->assertRedirect(route('portal.login'))->assertSessionHas('status', $said);
    Notification::assertSentTimes(PortalLink::class, 1);

    $token = ($this->tokenOf)(($this->linkOf)($account, 'reset'));
    $this->get("/portal/reset/{$token}")->assertOk()->assertSee('Choose a new password');

    Carbon::setTestNow(now()->addMinutes(61));
    $this->get("/portal/reset/{$token}")->assertOk()->assertSee('This link no longer works');
    Carbon::setTestNow(now()->subMinutes(61));

    $this->post("/portal/reset/{$token}", ['password' => 'New-Portal-2026', 'password_confirmation' => 'New-Portal-2026'])->assertRedirect(route('portal.home'));
    expect(Hash::check('New-Portal-2026', (string) $account->fresh()->password))->toBeTrue();
    Auth::guard('portal')->logout();
    $this->get("/portal/reset/{$token}")->assertOk()->assertSee('This link no longer works');
});

// ---- what a customer sees ---------------------------------------------------------------------------------------------------------------------------------

it('shows a customer only their own sent quotations, approved orders, invoices and tickets — another customer’s id is a 404 — and never an internal note', function () {
    $account = ($this->active)();

    $sent = ($this->sentQuotation)();
    $notSent = makeQuotation($this->acme, $this->bde, ($this->deal)(), [], null, 'approved', $this->approver);
    $order = makeSalesOrder($this->acme, $this->bde, ($this->deal)(), $this->customer, [], null, 'approved', $this->approver);
    $pending = makeSalesOrder($this->acme, $this->bde, ($this->deal)(), $this->customer, [], null, 'pending');
    $invoice = SalesInvoice::withoutGlobalScopes(Tenancy::SCOPES)->where('sales_order_id', $order->id)->sole();

    $theirs = ($this->sentQuotation)(($this->deal)($this->other));
    $theirOrder = makeSalesOrder($this->acme, $this->bde, ($this->deal)($this->other), $this->other, [], null, 'approved', $this->approver);
    $theirInvoice = SalesInvoice::withoutGlobalScopes(Tenancy::SCOPES)->where('sales_order_id', $theirOrder->id)->sole();

    // a ticket with a reply to the customer and an internal note
    $desk = makeUser(['Tele-caller'], [$this->acme], [$this->ahd]);
    $category = TicketCategory::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->where('code', 'COMPLAINT')->sole();
    ($this->staff)($desk);
    $ticket = ($this->do)(fn () => app(TicketService::class)->create(['location_id' => (string) $this->ahd->id, 'customer_ledger_id' => (string) $this->customer->id, 'category_id' => (string) $category->id,
        'priority' => '', 'subject' => 'Gearbox noisy', 'description' => 'Noisy since Friday.'], $desk));
    ($this->do)(fn () => app(TicketService::class)->reply($ticket, 'Our engineer comes tomorrow at 11.', 'customer', $desk));
    ($this->do)(fn () => app(TicketService::class)->reply($ticket->fresh(), 'Probably the bearing again — check the warranty first.', 'internal', $desk));
    $theirTicket = ($this->do)(fn () => app(TicketService::class)->create(['location_id' => (string) $this->ahd->id, 'customer_ledger_id' => (string) $this->other->id, 'category_id' => (string) $category->id,
        'priority' => '', 'subject' => 'Patel’s own problem', 'description' => 'Not for Shree Ganesh.'], $desk));

    ($this->portalAs)($account);
    $this->get('/portal/quotations')->assertOk()->assertSee($sent->displayNumber())->assertDontSee($notSent->quotation_number)->assertDontSee($theirs->quotation_number);
    $this->get('/portal/orders')->assertOk()->assertSee($order->so_number)->assertDontSee($pending->so_number)->assertDontSee($theirOrder->so_number);
    $this->get('/portal/invoices')->assertOk()->assertSee($invoice->invoice_number)->assertDontSee($theirInvoice->invoice_number);
    $this->get('/portal/tickets')->assertOk()->assertSee($ticket->ticket_number)->assertDontSee($theirTicket->ticket_number);

    $this->get("/portal/quotations/{$sent->id}")->assertOk()->assertSee('Awaiting your answer');
    $this->get("/portal/tickets/{$ticket->id}")->assertOk()->assertSee('Our engineer comes tomorrow at 11.')->assertDontSee('Probably the bearing again')->assertDontSee($desk->name);

    foreach ([
        "/portal/quotations/{$theirs->id}", "/portal/quotations/{$theirs->id}/pdf", "/portal/quotations/{$notSent->id}", "/portal/orders/{$theirOrder->id}", "/portal/orders/{$pending->id}",
        "/portal/orders/{$theirOrder->id}/pdf", "/portal/invoices/{$theirInvoice->id}", "/portal/invoices/{$theirInvoice->id}/pdf", "/portal/tickets/{$theirTicket->id}",
    ] as $path) {
        ($this->portalAs)($account);
        $this->get($path)->assertNotFound();
    }

    // the customer's own PDFs, each download on the record
    ($this->portalAs)($account);
    $this->get("/portal/quotations/{$sent->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
    $this->get("/portal/orders/{$order->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("/portal/invoices/{$invoice->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(PortalEvent::withoutGlobalScopes(Tenancy::SCOPES)->where('portal_user_id', $account->id)->where('event', 'downloaded')->count())->toBe(3);
});

// ---- answering a quotation --------------------------------------------------------------------------------------------------------------------------------

it('lets the customer accept a sent quotation only when the company allows it, through the quotation service, naming them in the history and telling the salesperson', function () {
    $account = ($this->active)();
    $quotation = ($this->sentQuotation)();

    ($this->portalAs)($account);
    $this->get("/portal/quotations/{$quotation->id}")->assertOk()->assertDontSee('Accept the quotation')->assertSee('please reply to your contact');
    $this->post("/portal/quotations/{$quotation->id}/accept", ['note' => 'Go ahead'])->assertForbidden();
    expect($quotation->fresh()->state)->toBe(QuotationState::Sent);

    app(SettingsService::class)->set('portal.quotation_answers', true, $this->acme->id);
    ($this->portalAs)($account);
    $this->get("/portal/quotations/{$quotation->id}")->assertOk()->assertSee('Accept the quotation');
    $this->post("/portal/quotations/{$quotation->id}/accept", ['note' => 'PO follows by e-mail'])->assertRedirect(route('portal.quotations.show', $quotation->id));

    $quotation->refresh();
    $entry = QuotationStateEntry::withoutGlobalScopes(Tenancy::SCOPES)->where('quotation_id', $quotation->id)->orderByDesc('id')->first();
    expect($quotation->state)->toBe(QuotationState::Accepted)->and($quotation->accepted_note)->toBe('PO follows by e-mail')->and($quotation->updated_by)->toBeNull()
        ->and($entry->to_state)->toBe(QuotationState::Accepted)->and($entry->portal_user_id)->toBe($account->id)->and($entry->actor_id)->toBeNull()
        ->and($entry->byWhom())->toBe('Ravi Shah (customer, through the portal)')
        ->and(PortalEvent::withoutGlobalScopes(Tenancy::SCOPES)->where('portal_user_id', $account->id)->where('event', 'quotation_accepted')->value('detail'))->toContain('PO follows by e-mail');
    Notification::assertSentTo($this->bde, PortalActivityNotice::class, fn (PortalActivityNotice $n) => str_contains($n->subject, 'accepted'));

    // the staff page shows who answered
    ($this->staff)($this->bde);
    ($this->do)(fn () => Livewire::test(QuotationShow::class, ['quotation' => $quotation->fresh()])->assertSee('Ravi Shah (customer, through the portal)'));

    // answered once: a second answer is refused
    ($this->portalAs)($account);
    $this->post("/portal/quotations/{$quotation->id}/decline", ['reason' => 'Changed our mind'])->assertSessionHasErrors('portal');
    expect($quotation->fresh()->state)->toBe(QuotationState::Accepted);
});

it('refuses a decline without a reason, an out-of-date or replaced revision, and another customer’s quotation even through the service', function () {
    app(SettingsService::class)->set('portal.quotation_answers', true, $this->acme->id);
    $account = ($this->active)();
    $quotation = ($this->sentQuotation)();

    ($this->portalAs)($account);
    $this->post("/portal/quotations/{$quotation->id}/decline", ['reason' => '  '])->assertSessionHasErrors('reason');
    expect($quotation->fresh()->state)->toBe(QuotationState::Sent);

    // past its valid-until date it can no longer be accepted
    Carbon::setTestNow($quotation->valid_until->copy()->addDay()->setTime(10, 0));
    ($this->portalAs)($account);
    $this->post("/portal/quotations/{$quotation->id}/accept")->assertSessionHasErrors('portal');
    Carbon::setTestNow('2026-10-12 09:40:00');

    // a newer revision replaces it
    ($this->staff)($this->bde);
    $rev = ($this->do)(fn () => app(QuotationService::class)->revise($quotation->fresh(), $this->bde, 'New quantity'));
    ($this->portalAs)($account);
    $this->post("/portal/quotations/{$quotation->id}/accept")->assertSessionHasErrors('portal');
    $this->get("/portal/quotations/{$rev->id}")->assertNotFound();     // a revision not sent yet is not theirs to see

    $theirs = ($this->sentQuotation)(($this->deal)($this->other));
    expect(fn () => ($this->do)(fn () => app(QuotationService::class)->answerForCustomer($theirs, true, null, $account)))->toThrow(FieldRuleException::class, 'This quotation is not addressed to your company.');
    expect($theirs->fresh()->state)->toBe(QuotationState::Sent);
});

// ---- tickets ----------------------------------------------------------------------------------------------------------------------------------------------

it('raises a ticket for the account’s own customer and branch, takes the customer’s messages without counting them as a reply, and wakes a ticket waiting for them', function () {
    $account = ($this->active)();
    $order = makeSalesOrder($this->acme, $this->bde, ($this->deal)(), $this->customer, [], null, 'approved', $this->approver);
    $theirOrder = makeSalesOrder($this->acme, $this->bde, ($this->deal)($this->other), $this->other, [], null, 'approved', $this->approver);
    $query = TicketCategory::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->where('code', 'QUERY')->sole();

    ($this->portalAs)($account);
    $this->post('/portal/tickets', ['category_id' => $query->id, 'subject' => 'Test certificate', 'description' => 'Please send the test certificate of the batch.', 'sales_order_id' => $theirOrder->id])
        ->assertSessionHasErrors('sales_order_id');
    $this->post('/portal/tickets', ['category_id' => $query->id, 'subject' => 'Test certificate', 'description' => 'Please send the test certificate of the batch.', 'sales_order_id' => $order->id,
        'customer_ledger_id' => $this->other->id, 'location_id' => $this->mum->id])->assertRedirect();

    $ticket = Ticket::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->latest('id')->first();
    expect($ticket->customer_ledger_id)->toBe($this->customer->id)->and($ticket->location_id)->toBe($this->ahd->id)        // never what the browser said
        ->and($ticket->ticket_number)->toStartWith('TK/AHD/')->and($ticket->owner_id)->toBeNull()->and($ticket->sales_order_id)->toBe($order->id)
        ->and($ticket->contact_email)->toBe('ravi@ganesh.example')->and($ticket->created_by)->toBeNull()
        ->and(DB::table('ticket_history')->where('ticket_id', $ticket->id)->value('portal_user_id'))->toBe($account->id);

    // the desk takes it and asks the customer something
    $desk = makeUser(['Tele-caller'], [$this->acme], [$this->ahd]);
    ($this->staff)($desk);
    ($this->do)(fn () => app(TicketService::class)->take($ticket, $desk));
    ($this->do)(fn () => app(TicketService::class)->move($ticket->fresh(), 'waiting_customer', 'Which batch?', $desk));

    ($this->portalAs)($account);
    $this->post("/portal/tickets/{$ticket->id}/reply", ['body' => 'Batch B-2210, delivered on 3 October.'])->assertRedirect(route('portal.tickets.show', $ticket->id));

    $ticket->refresh();
    $note = TicketNote::withoutGlobalScopes(Tenancy::SCOPES)->where('ticket_id', $ticket->id)->sole();
    expect($ticket->state)->toBe('in_progress')->and($ticket->first_responded_at)->toBeNull()                    // the customer writing is not our reply
        ->and($note->portal_user_id)->toBe($account->id)->and($note->user_id)->toBeNull()->and($note->visibility)->toBe('customer');
    Notification::assertSentTo($desk, PortalActivityNotice::class);

    // the staff page marks it as the customer's
    ($this->staff)($desk);
    ($this->do)(fn () => Livewire::test(TicketShow::class, ['ticket' => $ticket->fresh()])->assertSee('From the customer, through the portal')->assertSee('Batch B-2210'));

    // resolved: the customer raises a new one instead of writing on it
    ($this->do)(fn () => app(TicketService::class)->resolve($ticket->fresh(), 'Certificate e-mailed to the customer.', $desk));
    ($this->portalAs)($account);
    $this->post("/portal/tickets/{$ticket->id}/reply", ['body' => 'Thanks'])->assertSessionHasErrors('portal');

    // with tickets switched off for the portal they are not there at all
    app(SettingsService::class)->set('portal.tickets', false, $this->acme->id);
    ($this->portalAs)($account);
    $this->get('/portal/tickets')->assertNotFound();
});

// ---- preferences and staff columns --------------------------------------------------------------------------------------------------------------------------

it('keeps contact preferences in the consent history: the proved e-mail either way, the unproved mobile only off', function () {
    $account = ($this->active)();
    $consent = fn (Channel $c, string $a) => ($this->do)(fn () => app(ConsentService::class)->latest($c, $a, $this->acme->id));

    ($this->portalAs)($account);
    $this->get('/portal/account')->assertOk()->assertSee('News and offers by e-mail')->assertSee('WhatsApp messages');

    $this->post('/portal/account/preference', ['channel' => 'email', 'status' => 'opted_in'])->assertRedirect(route('portal.account'));
    expect($consent(Channel::Email, 'ravi@ganesh.example')?->status)->toBe('opted_in')->and($consent(Channel::Email, 'ravi@ganesh.example')?->source)->toBe('portal');

    $this->post('/portal/account/preference', ['channel' => 'whatsapp', 'status' => 'opted_in'])->assertSessionHasErrors('preference');
    $this->post('/portal/account/preference', ['channel' => 'whatsapp', 'status' => 'opted_out'])->assertRedirect();
    $this->post('/portal/account/preference', ['channel' => 'email', 'status' => 'bogus'])->assertSessionHasErrors('preference');

    $mobile = ContactNormalizer::address(Channel::WhatsApp, '9825012345');
    expect($consent(Channel::WhatsApp, (string) $mobile)?->status)->toBe('opted_out')
        ->and(PortalEvent::withoutGlobalScopes(Tenancy::SCOPES)->where('portal_user_id', $account->id)->where('event', 'preference_changed')->count())->toBe(2);

    // the password: the current one is asked for
    $this->post('/portal/account/password', ['current_password' => 'wrong', 'password' => 'Newer-Portal-2026', 'password_confirmation' => 'Newer-Portal-2026'])->assertSessionHasErrors('current_password');
    $this->post('/portal/account/password', ['current_password' => 'Portal-Pass-2026', 'password' => 'Newer-Portal-2026', 'password_confirmation' => 'Newer-Portal-2026'])->assertRedirect(route('portal.account'));
});

it('never stamps a customer into a staff column, even with a staff session open in the same browser', function () {
    $account = ($this->active)();
    $query = TicketCategory::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->where('code', 'QUERY')->sole();

    // the manager is signed in to the staff side in the same session
    ($this->staff)($this->manager);
    Auth::guard('portal')->setUser($account);
    $this->post('/portal/tickets', ['category_id' => $query->id, 'subject' => 'Copy of the invoice', 'description' => 'Please send a copy of the last invoice.'])->assertRedirect();

    $ticket = Ticket::withoutGlobalScopes(Tenancy::SCOPES)->latest('id')->first();
    expect($ticket->created_by)->toBeNull()->and($ticket->updated_by)->toBeNull()                         // neither the customer's id nor the manager's
        ->and(DB::table('activity_log')->where('subject_type', 'ticket')->where('subject_id', $ticket->id)->where('event', 'ticket_open')->value('causer_type'))->toBe('portal_user')
        ->and(config('auth.defaults.guard'))->toBe('web')->and(Auth::user()?->is($this->manager))->toBeTrue();
});

// ---- staff screens ----------------------------------------------------------------------------------------------------------------------------------------

it('lists the company’s accounts to staff who may see them, opens one only within the company, and shows them on Customer 360', function () {
    // another company and its own account, built before anyone signs in
    $beta = makeCompany('BETA');
    seedDefaults($beta);
    $betaBranch = makeLocation($beta, 'BOM');
    app(SettingsService::class)->set('portal.enabled', true, $beta->id);
    $betaManager = makeUser(['Sales Manager'], [$beta]);
    $betaCustomer = makeCustomer($beta, 'Beta Buyer');
    ($this->staff)($betaManager);
    $betaAccount = inCompany($beta, fn () => app(PortalAccountService::class)->invite(['customer_ledger_id' => (string) $betaCustomer->id, 'location_id' => (string) $betaBranch->id, 'name' => 'Beta Person', 'email' => 'person@beta.example'], $betaManager)['account']);

    $account = ($this->invite)();

    ($this->staff)($this->manager);
    ($this->do)(function () use ($account, $betaAccount) {
        Livewire::test(PortalAccountList::class)->assertOk()->assertSee('Ravi Shah')->assertDontSee('Beta Person');
        Livewire::test(PortalAccountShow::class, ['account' => $betaAccount->id])->assertNotFound();
        Livewire::test(Customer360Page::class, ['customer' => $this->customer->id])->assertSee('Customer portal access')->assertSee('Ravi Shah');
        Livewire::test(PortalAccountShow::class, ['account' => $account->id])->call('startRevoking')->set('reason', 'x')->call('revokeAccess')->assertHasErrors('reason');
        expect($account->fresh()->state)->toBe('invited');
    });

    // a salesperson sees, but cannot invite or revoke
    ($this->staff)($this->bde);
    ($this->do)(function () use ($account) {
        Livewire::test(PortalAccountList::class)->assertOk()->assertSee('Ravi Shah')->assertDontSee('Invite someone')->call('startInvite')->assertForbidden();
        Livewire::test(PortalAccountShow::class, ['account' => $account->id])->assertDontSee('Revoke access')->call('startRevoking')->assertForbidden();
    });

    // nobody without the right
    $capa = makeUser(['CAPA Owner'], [$this->acme]);
    ($this->staff)($capa);
    ($this->do)(fn () => Livewire::test(PortalAccountList::class)->assertForbidden());
});
