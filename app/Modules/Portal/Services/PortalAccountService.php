<?php

namespace App\Modules\Portal\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Notifications\PortalLink;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The one door for customer portal accounts. Staff **invite** one of a customer's people (an approved, active customer; a branch the inviter works in),
 * **send the invitation again**, **change** the name / mobile / branch, **revoke** access (with a reason; it ends on the customer's next click) and **open
 * it again** (a fresh invitation; the old password is forgotten). The customer **accepts** the invitation by choosing a password, may ask for a **reset**
 * and may **change** their password. A link carries a random token that is stored only as its SHA-256, works once, and runs out (invitation:
 * `portal.invite_days`; reset: an hour). Links are e-mailed to the account's own address and **never shown to staff**: a person who could set the
 * password could answer quotations in the customer's name. Every step is a `portal_events` row; staff steps are also in the audit log.
 */
final class PortalAccountService
{
    public const RESET_MINUTES = 60;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SettingsService $settings,
        private readonly LedgerLookup $ledgers,
        private readonly PortalLog $log,
    ) {}

    /**
     * @param  array<string, mixed>  $input  customer_ledger_id, location_id, name, email, mobile (optional)
     * @return array{account: PortalUser, mailed: bool}
     *
     * @throws ValidationException|AuthorizationException|FieldRuleException
     */
    public function invite(array $input, User $actor): array
    {
        Gate::forUser($actor)->authorize('create', PortalUser::class);
        $companyId = (int) $this->tenant->activeCompanyId();
        $this->assertEnabled($companyId);

        $errors = [];
        $customer = is_numeric($input['customer_ledger_id'] ?? null) ? $this->ledgers->usable((int) $input['customer_ledger_id'], LedgerType::Customer) : null;

        if ($customer === null) {
            $errors['customer_ledger_id'] = 'Choose an approved, active customer.';
        }

        $email = Str::lower(trim((string) ($input['email'] ?? '')));

        if ($email === '' || mb_strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Give the person’s own e-mail address: the invitation goes there.';
        } elseif (PortalUser::query()->where('email', $email)->exists()) {
            $errors['email'] = 'This e-mail address already has a portal account. If its access was revoked, open it again from that account.';
        }

        $details = $this->details($input, $actor, $companyId, $errors);

        if ($errors !== [] || $customer === null) {
            throw ValidationException::withMessages($errors);
        }

        $token = Str::random(48);

        $account = DB::transaction(function () use ($companyId, $customer, $email, $details, $token, $actor) {
            $account = new PortalUser;
            $account->forceFill([
                'company_id' => $companyId, 'customer_ledger_id' => $customer->id, 'email' => $email, 'state' => 'invited', 'invited_at' => now(), 'invited_by' => $actor->getKey(),
                ...$details, ...$this->tokenColumns($token, 'invite', $companyId),
            ])->save();

            $this->log->record($account, 'invited', $customer, "Invited for {$customer->name}", $actor);
            $this->audit($account, $actor, 'portal_invited', 'Invited to the customer portal');

            return $account;
        });

        return ['account' => $account, 'mailed' => $this->mail($account, $token, 'invite')];
    }

    /**
     * A new invitation for an account that has not accepted one: the earlier link stops working.
     *
     * @throws AuthorizationException|FieldRuleException
     */
    public function resendInvitation(PortalUser $account, User $actor): bool
    {
        Gate::forUser($actor)->authorize('manage', $account);
        $this->assertEnabled((int) $account->company_id);
        $token = Str::random(48);

        $fresh = DB::transaction(function () use ($account, $token, $actor) {
            $fresh = PortalUser::query()->lockForUpdate()->findOrFail($account->id);

            if ($fresh->state !== 'invited') {
                throw new FieldRuleException($fresh->state === 'active' ? 'This person has already accepted the invitation.' : 'Access was revoked: open it again instead.');
            }

            $fresh->forceFill([...$this->tokenColumns($token, 'invite', (int) $fresh->company_id), 'invited_at' => now(), 'invited_by' => $actor->getKey()])->save();
            $this->log->record($fresh, 'invitation_resent', null, null, $actor);

            return $fresh;
        });

        return $this->mail($fresh, $token, 'invite');
    }

    /**
     * @param  array<string, mixed>  $input  name, mobile, location_id
     *
     * @throws ValidationException|AuthorizationException
     */
    public function update(PortalUser $account, array $input, User $actor): PortalUser
    {
        Gate::forUser($actor)->authorize('manage', $account);
        $errors = [];
        $details = $this->details($input, $actor, (int) $account->company_id, $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $account->forceFill($details)->save();
        $this->audit($account, $actor, 'portal_updated', 'Portal account details changed');

        return $account->refresh();
    }

    /**
     * Take access away. The customer is signed out on their next request (the portal asks `PortalAccess::problem()` every time) and any link that is out stops working.
     *
     * @throws ValidationException|AuthorizationException|FieldRuleException
     */
    public function revoke(PortalUser $account, string $reason, User $actor): PortalUser
    {
        Gate::forUser($actor)->authorize('manage', $account);
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 300) {
            throw ValidationException::withMessages(['reason' => 'Say why access is being revoked (3 to 300 characters).']);
        }

        return DB::transaction(function () use ($account, $reason, $actor) {
            $fresh = PortalUser::query()->lockForUpdate()->findOrFail($account->id);

            if ($fresh->state === 'revoked') {
                throw new FieldRuleException('Access was already revoked.');
            }

            $fresh->forceFill([
                'state' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $actor->getKey(), 'revoke_reason' => $reason,
                'token_hash' => null, 'token_purpose' => null, 'token_expires_at' => null, 'remember_token' => Str::random(60),
            ])->save();

            $this->log->record($fresh, 'revoked', null, $reason, $actor);
            $this->audit($fresh, $actor, 'portal_revoked', 'Portal access revoked', ['reason' => $reason]);

            return $fresh;
        });
    }

    /**
     * Open a revoked account again: it goes back to "invited" with a new invitation, and the old password is forgotten.
     *
     * @return array{account: PortalUser, mailed: bool}
     *
     * @throws AuthorizationException|FieldRuleException
     */
    public function reopen(PortalUser $account, User $actor): array
    {
        Gate::forUser($actor)->authorize('manage', $account);
        $this->assertEnabled((int) $account->company_id);
        $token = Str::random(48);

        $fresh = DB::transaction(function () use ($account, $token, $actor) {
            $fresh = PortalUser::query()->lockForUpdate()->findOrFail($account->id);

            if ($fresh->state !== 'revoked') {
                throw new FieldRuleException('Only an account whose access was revoked can be opened again.');
            }

            if ($this->ledgers->usable((int) $fresh->customer_ledger_id, LedgerType::Customer) === null) {
                throw new FieldRuleException('The customer is no longer approved and active: put that right first.');
            }

            $fresh->forceFill([
                'state' => 'invited', 'password' => null, 'revoked_at' => null, 'revoked_by' => null, 'revoke_reason' => null, 'activated_at' => null,
                'invited_at' => now(), 'invited_by' => $actor->getKey(), ...$this->tokenColumns($token, 'invite', (int) $fresh->company_id),
            ])->save();

            $this->log->record($fresh, 'reopened', null, null, $actor);
            $this->audit($fresh, $actor, 'portal_reopened', 'Portal access opened again');

            return $fresh;
        });

        return ['account' => $fresh, 'mailed' => $this->mail($fresh, $token, 'invite')];
    }

    // ---- the customer's own steps ---------------------------------------------------------------------------------------------------

    /** The account a link belongs to, if the link is still good. */
    public function forToken(string $token, string $purpose): ?PortalUser
    {
        if (strlen($token) < 20 || strlen($token) > 100) {
            return null;
        }

        $account = PortalUser::query()->where('token_hash', hash('sha256', $token))->where('token_purpose', $purpose)->first();

        if ($account === null || $account->token_expires_at === null || $account->token_expires_at->isPast()) {
            return null;
        }

        return match ($purpose) {
            'invite' => $account->state === 'invited' ? $account : null,
            'reset' => $account->state === 'active' ? $account : null,
            default => null,
        };
    }

    /**
     * Accept an invitation (purpose `invite`) or a reset link (`reset`) by choosing a password. The link works once.
     *
     * @param  array<string, mixed>  $input  password, password_confirmation
     *
     * @throws ValidationException|FieldRuleException
     */
    public function setPassword(string $token, string $purpose, array $input): PortalUser
    {
        Validator::make($input, ['password' => ['required', 'string', 'max:200', Password::defaults(), 'confirmed']])->validate();

        return DB::transaction(function () use ($token, $purpose, $input) {
            $found = $this->forToken($token, $purpose);
            $fresh = $found === null ? null : PortalUser::query()->lockForUpdate()->find($found->id);

            if ($fresh === null || $fresh->token_hash !== hash('sha256', $token)) {
                throw new FieldRuleException('This link has run out or has already been used. Ask for a new one.');
            }

            $fresh->forceFill([
                'password' => (string) $input['password'], 'token_hash' => null, 'token_purpose' => null, 'token_expires_at' => null, 'remember_token' => Str::random(60),
                ...($purpose === 'invite' ? ['state' => 'active', 'activated_at' => now()] : []),
            ])->save();

            $this->log->record($fresh, $purpose === 'invite' ? 'activated' : 'password_reset');

            return $fresh;
        });
    }

    /**
     * Someone asked for a new password for this address. Nothing is said about whether the address has an account: the caller answers the same either way.
     */
    public function requestReset(string $email): void
    {
        $email = Str::lower(trim($email));
        $account = $email === '' ? null : PortalUser::query()->where('email', $email)->where('state', 'active')->first();

        if ($account === null || ! $this->settings->get('portal.enabled', (int) $account->company_id)) {
            return;
        }

        $token = Str::random(48);
        $account->forceFill($this->tokenColumns($token, 'reset', (int) $account->company_id))->save();
        $this->log->record($account, 'reset_requested');
        $this->mail($account, $token, 'reset');
    }

    /**
     * @param  array<string, mixed>  $input  current_password, password, password_confirmation
     *
     * @throws ValidationException
     */
    public function changePassword(PortalUser $account, array $input): void
    {
        Validator::make($input, ['current_password' => ['required', 'string'], 'password' => ['required', 'string', 'max:200', Password::defaults(), 'confirmed']])->validate();

        if ($account->password === null || ! Hash::check((string) $input['current_password'], $account->password)) {
            throw ValidationException::withMessages(['current_password' => 'That is not your current password.']);
        }

        $account->forceFill(['password' => (string) $input['password']])->save();
        $this->log->record($account, 'password_changed');
    }

    public function signedIn(PortalUser $account): void
    {
        $account->forceFill(['last_login_at' => now()])->save();
        $this->log->record($account, 'signed_in');
    }

    /** A sign-in with a known address that failed (wrong password, or the account cannot use the portal). An unknown address leaves no trace. */
    public function refused(string $email, string $why): void
    {
        $account = PortalUser::query()->where('email', Str::lower(trim($email)))->first();

        if ($account !== null) {
            $this->log->record($account, 'sign_in_refused', null, $why);
        }
    }

    // ---- inside -------------------------------------------------------------------------------------------------------------------

    /** @throws FieldRuleException */
    private function assertEnabled(int $companyId): void
    {
        if (! $this->settings->get('portal.enabled', $companyId)) {
            throw new FieldRuleException('The customer portal is switched off for this company: switch it on in Settings (Customer portal) first.');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $errors
     * @return array{name: string, mobile: string|null, location_id: int}
     */
    private function details(array $input, User $actor, int $companyId, array &$errors): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['name'] ?? '')));
        $mobile = trim((string) ($input['mobile'] ?? ''));
        $locationId = is_numeric($input['location_id'] ?? null) ? (int) $input['location_id'] : 0;
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if (mb_strlen($name) < 2 || mb_strlen($name) > 150) {
            $errors['name'] = 'Give the person’s name (2 to 150 characters).';
        }

        if ($mobile !== '' && preg_match('/^\+?[0-9 ()-]{6,20}$/', $mobile) !== 1) {
            $errors['mobile'] = 'That is not a phone number.';
        }

        if (Location::query()->whereKey($locationId)->where('company_id', $companyId)->where('status', 'active')->doesntExist() || ($reach !== null && ! in_array($locationId, $reach, true))) {
            $errors['location_id'] = 'Choose the branch that serves this customer (one you work in).';
        }

        return ['name' => $name, 'mobile' => $mobile === '' ? null : $mobile, 'location_id' => $locationId];
    }

    /** @return array{token_hash: string, token_purpose: string, token_expires_at: Carbon} */
    private function tokenColumns(string $token, string $purpose, int $companyId): array
    {
        $expires = $purpose === 'invite'
            ? now()->addDays(max(1, (int) $this->settings->get('portal.invite_days', $companyId)))
            : now()->addMinutes(self::RESET_MINUTES);

        return ['token_hash' => hash('sha256', $token), 'token_purpose' => $purpose, 'token_expires_at' => $expires];
    }

    /** E-mail the link. A failure is logged (never with the link) and recorded on the account; the step itself stands and can be repeated. */
    private function mail(PortalUser $account, string $token, string $purpose): bool
    {
        $company = Company::withoutGlobalScopes(Tenancy::SCOPES)->find($account->company_id, ['id', 'name']);

        try {
            $account->notify(new PortalLink($purpose, $purpose === 'invite' ? route('portal.invitation', ['token' => $token]) : route('portal.reset', ['token' => $token]),
                (string) ($company->name ?? config('app.name')), $account->token_expires_at?->copy()));

            return true;
        } catch (Throwable $e) {
            Log::warning('A customer portal e-mail could not be sent.', ['portal_user' => $account->id, 'purpose' => $purpose, 'error' => $e::class]);
            $this->log->record($account, 'invitation_failed', null, $purpose === 'invite' ? 'The invitation e-mail could not be sent.' : 'The reset e-mail could not be sent.');

            return false;
        }
    }

    /** @param  array<string, mixed>  $properties */
    private function audit(PortalUser $account, User $actor, string $event, string $description, array $properties = []): void
    {
        activity('portal')->causedBy($actor)->performedOn($account)->event($event)
            ->withProperties(['email' => $account->email, 'customer_ledger_id' => $account->customer_ledger_id, ...$properties])->log($description);
    }
}
