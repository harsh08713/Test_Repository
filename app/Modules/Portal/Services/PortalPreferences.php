<?php

namespace App\Modules\Portal\Services;

use App\Modules\Marketing\Enums\Channel;
use App\Modules\Marketing\Services\ConsentService;
use App\Modules\Marketing\Services\ContactNormalizer;
use App\Modules\Portal\Models\PortalUser;
use Illuminate\Validation\ValidationException;

/**
 * A customer's own contact preferences, kept in the company's consent history (`ConsentService`, source `portal`). The verification the brief asks for is
 * what the portal can actually prove:
 *  - the account's **e-mail address** was proved when the invitation sent to it was accepted, so the person may opt in to, or out of, marketing e-mail;
 *  - the account's **mobile number** was typed in by staff and has never been proved (no SMS code is sent), so the person may only **opt out** of WhatsApp and
 *    SMS here. Opting a number in needs it confirmed, which is done by the company, not by a click.
 * An opt-out always wins (ConsentService) — for messages about their orders as much as for marketing.
 */
final class PortalPreferences
{
    public function __construct(private readonly ConsentService $consent, private readonly PortalLog $log) {}

    /**
     * Where each address stands now.
     *
     * @return list<array{channel: Channel, address: string, status: string|null, may_opt_in: bool}>
     */
    public function current(PortalUser $account): array
    {
        $rows = [];

        foreach ($this->addresses($account) as [$channel, $address]) {
            $latest = $this->consent->latest($channel, $address, (int) $account->company_id);
            $rows[] = ['channel' => $channel, 'address' => $address, 'status' => $latest?->status, 'may_opt_in' => $channel === Channel::Email];
        }

        return $rows;
    }

    /** @throws ValidationException */
    public function set(PortalUser $account, string $channel, string $status): void
    {
        $chosen = Channel::tryFrom($channel);
        $address = null;

        foreach ($this->addresses($account) as [$c, $a]) {
            if ($c === $chosen) {
                $address = $a;
            }
        }

        if ($chosen === null || $address === null || ! in_array($status, ['opted_in', 'opted_out'], true)) {
            throw ValidationException::withMessages(['preference' => 'Choose one of the preferences shown.']);
        }

        if ($status === 'opted_in' && $chosen !== Channel::Email) {
            throw ValidationException::withMessages(['preference' => 'A mobile number is switched on for messages only once it has been confirmed. Please ask us to do it.']);
        }

        $before = $this->consent->latest($chosen, $address, (int) $account->company_id)?->status;
        $this->consent->record($chosen, $address, $status, 'portal', "By {$account->name} through the customer portal", null, (int) $account->company_id);

        if ($before !== $status) {
            $this->log->record($account, 'preference_changed', null, $chosen->label().': '.($status === 'opted_in' ? 'yes' : 'no'));
        }
    }

    /** @return list<array{0: Channel, 1: string}> */
    private function addresses(PortalUser $account): array
    {
        $out = [];
        $email = ContactNormalizer::address(Channel::Email, $account->email);
        $mobile = ContactNormalizer::address(Channel::WhatsApp, $account->mobile);

        if ($email !== null) {
            $out[] = [Channel::Email, $email];
        }

        if ($mobile !== null) {
            $out[] = [Channel::WhatsApp, $mobile];
            $out[] = [Channel::Sms, $mobile];
        }

        return $out;
    }
}
