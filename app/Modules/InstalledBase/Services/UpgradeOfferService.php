<?php

namespace App\Modules\InstalledBase\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\CRM\Models\LeadSource;
use App\Modules\CRM\Services\LeadService;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\InstalledBase\Models\UpgradeOfferBuyback;
use App\Modules\InstalledBase\Models\UpgradeOfferItem;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Exceptions\RateNotFoundException;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\LedgerAddress;
use App\Modules\Masters\Models\State;
use App\Modules\Masters\Models\Unit;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Masters\Services\RateService;
use App\Modules\Masters\Services\UomConverter;
use App\Modules\Masters\Support\RateQuote;
use App\Modules\Sales\Services\TaxService;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\GstRegistrations;
use App\Modules\Shared\Services\NumberSeriesService;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Upgrade offers with buyback — the one door for their data (HC2).
 *
 * An offer is made for **one approved customer** at **a branch the person works in**. Its **new machines** are approved, active items priced **only from the
 * rate master** (RateService, the branch's standard rate on the offer date); a different rate is an override that needs `rate.override` and a reason and is
 * recorded through RateService::recordOverride (audited). GST comes from TaxService: the branch's GST registration (GstRegistrations) against the customer's
 * state. Its **buybacks** are the customer's own machines in service, each on no other live offer, valued by BuybackValuer from age and condition (the
 * suggestion); a higher value, or one with no suggestion, needs a reason. The buyback total may not exceed the new machines' total; the net payable is the
 * difference. The **invoice stays at the full price of the new machines** — the buyback is a separate credit settled against payment (GST is not reduced by it).
 *
 * Approval (maker–checker, graded by the buyback total) comes before **sending**; then the customer **accepts** (an existing-customer enquiry can be made from it
 * through LeadService), **declines**, or the offer **expires** after its valid-until date; it can be **cancelled** before an answer. Declined, expired and
 * cancelled offers free their machines; an accepted offer's old machines are **collected** one by one and leave service as bought back. Every change takes the
 * offer's row lock first; a machine's place on a live offer is also a unique key (`live_flag`).
 *
 * Input: ['location_id', 'customer_ledger_id', 'owner_id', 'offer_date', 'valid_until', 'place_of_supply', 'terms', 'remarks',
 *         'items' => [['item_id', 'unit_id', 'quantity', 'rate', 'rate_reason'], …], 'buybacks' => [['installed_machine_id', 'condition', 'buyback_value', 'value_reason'], …]]
 */
final class UpgradeOfferService
{
    public const MAX_LINES = 20;

    public const MAX_VALID_DAYS = 180;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSeriesService $numbers,
        private readonly ItemLookup $items,
        private readonly LedgerLookup $ledgers,
        private readonly UomConverter $units,
        private readonly RateService $rates,
        private readonly TaxService $tax,
        private readonly GstRegistrations $registrations,
        private readonly BuybackValuer $valuer,
        private readonly InstalledBaseService $machines,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input, User $actor): UpgradeOffer
    {
        $data = $this->validated($input, $actor, null);

        return DB::transaction(function () use ($data, $actor) {
            $number = $this->numbers->next(DocumentType::UpgradeOffer, $data['location_id'], now()->startOfDay());   // the number first: requests queue on the series

            $offer = new UpgradeOffer;
            $offer->forceFill([
                'company_id' => (int) $this->tenant->activeCompanyId(), 'location_id' => $data['location_id'], 'offer_number' => $number,
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $data['header']);
            $offer->save();

            $this->writeLines($offer, $data, $actor);

            activity('upgrade_offers')->causedBy($actor)->performedOn($offer)->event('created')
                ->withProperties(['grand_total' => (string) $offer->grand_total, 'buyback_total' => (string) $offer->buyback_total])->log('created');

            return $offer->refresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function update(UpgradeOffer $offer, array $input, User $actor): UpgradeOffer
    {
        return DB::transaction(function () use ($offer, $input, $actor) {
            $fresh = $this->lock($offer);

            if (! $fresh->isEditableByWorkflow() || ! $fresh->isOpen()) {
                throw new FieldRuleException('An offer that is waiting for approval, approved or sent cannot be changed.');
            }

            $data = $this->validated($input, $actor, $fresh);

            $fresh->items()->get()->each->forceDelete();          // outright: the old lines must free their line numbers
            $fresh->buybacks()->get()->each->delete();            // and the machines their place on a live offer
            $fresh->forceFill(['location_id' => $data['location_id'], 'updated_by' => $actor->getKey()] + $data['header'])->save();
            $this->writeLines($fresh, $data, $actor);

            activity('upgrade_offers')->causedBy($actor)->performedOn($fresh)->event('updated')
                ->withProperties(['grand_total' => (string) $fresh->grand_total, 'buyback_total' => (string) $fresh->buyback_total])->log('updated');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * What a typed offer comes to, without saving it — the form's live figures and the save share the arithmetic.
     *
     * @param  array<string, mixed>  $input
     * @return array{lines: list<array<string, mixed>>, buybacks: list<array<string, mixed>>, totals: array<string, string>, supply_type: string|null, problems: list<string>}
     */
    public function preview(array $input, User $actor): array
    {
        try {
            $data = $this->validated($input, $actor, null, preview: true);
        } catch (ValidationException $e) {
            return ['lines' => [], 'buybacks' => [], 'totals' => ['taxable' => '0.00', 'tax' => '0.00', 'grand_total' => '0.00', 'buyback' => '0.00', 'net' => '0.00'], 'supply_type' => null,
                'problems' => array_values(array_map(fn ($m) => (string) $m[0], $e->errors()))];
        }

        return ['lines' => $data['lines'], 'buybacks' => $data['buybacks'], 'supply_type' => $data['header']['supply_type'], 'problems' => [], 'totals' => [
            'taxable' => $data['header']['taxable_value'], 'tax' => $data['header']['tax_amount'], 'grand_total' => $data['header']['grand_total'],
            'buyback' => $data['header']['buyback_total'], 'net' => $data['header']['net_payable'],
        ]];
    }

    /** Why the offer cannot be sent for approval right now, or null. */
    public function problemBeforeApproval(UpgradeOffer $offer): ?string
    {
        if (! $offer->isOpen()) {
            return 'Only an offer that has not been sent can be sent for approval.';
        }

        if ($offer->valid_until->toDateString() < now()->toDateString()) {
            return 'The offer was valid until '.$offer->valid_until->format('d-m-Y').': change the date before sending it for approval.';
        }

        if ($offer->items()->doesntExist()) {
            return 'Add the new machines on offer first.';
        }

        foreach ($offer->items()->get() as $line) {
            if ($this->items->usable((int) $line->item_id) === null) {
                return "Line {$line->line_no} ({$line->item_name}) is no longer an approved, active item.";
            }
        }

        foreach ($offer->buybacks()->get() as $buyback) {
            $machine = InstalledMachine::query()->find($buyback->installed_machine_id);

            if ($machine === null || ! $machine->inService()) {
                return "The machine on buyback line {$buyback->line_no} is no longer in service.";
            }
        }

        return null;
    }

    /** @throws FieldRuleException */
    public function send(UpgradeOffer $offer, User $actor): UpgradeOffer
    {
        return DB::transaction(function () use ($offer, $actor) {
            $fresh = $this->lock($offer);

            if (! $fresh->isApproved() || ! $fresh->isOpen()) {
                throw new FieldRuleException('Only an approved offer that has not been sent can be sent.');
            }

            if ($fresh->valid_until->toDateString() < now()->toDateString()) {
                throw new FieldRuleException('The offer was valid until '.$fresh->valid_until->format('d-m-Y').': it can no longer be sent.');
            }

            $fresh->forceFill(['stage' => 'sent', 'sent_at' => now(), 'updated_by' => $actor->getKey()])->save();
            activity('upgrade_offers')->causedBy($actor)->performedOn($fresh)->event('sent')->log('sent');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * The customer accepted (while the offer is valid). The old machines are then collected one by one (`collect`).
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function accept(UpgradeOffer $offer, string $note, User $actor): UpgradeOffer
    {
        $note = $this->note($note, 0);

        return DB::transaction(function () use ($offer, $note, $actor) {
            $fresh = $this->lock($offer);

            if ($fresh->stage !== 'sent') {
                throw new FieldRuleException('Only an offer that was sent can be accepted.');
            }

            if ($fresh->valid_until->toDateString() < now()->toDateString()) {
                throw new FieldRuleException('The offer was valid until '.$fresh->valid_until->format('d-m-Y').': make a new offer.');
            }

            $fresh->forceFill(['stage' => 'accepted', 'answered_at' => now(), 'answer_note' => $note, 'updated_by' => $actor->getKey()])->save();
            activity('upgrade_offers')->causedBy($actor)->performedOn($fresh)->event('accepted')->withProperties(['note' => $note])->log('accepted');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * The customer said no (a reason): the machines are free again.
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function decline(UpgradeOffer $offer, string $reason, User $actor): UpgradeOffer
    {
        return $this->end($offer, 'declined', ['sent'], $this->note($reason, 3), $actor);
    }

    /**
     * Withdraw an offer that has no answer (a reason) — not while it waits for approval.
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function cancel(UpgradeOffer $offer, string $reason, User $actor): UpgradeOffer
    {
        return $this->end($offer, 'cancelled', ['open', 'sent'], $this->note($reason, 3), $actor);
    }

    /** Sent offers past their valid-until date with no answer become expired; their machines are free again. @return int how many */
    public function expireDue(?CarbonInterface $today = null): int
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $count = 0;

        foreach (UpgradeOffer::query()->overdue($today)->pluck('id') as $id) {
            $count += DB::transaction(function () use ($id, $today) {
                $fresh = UpgradeOffer::query()->lockForUpdate()->find($id);

                if ($fresh === null || $fresh->stage !== 'sent' || $fresh->valid_until->toDateString() >= $today->toDateString()) {
                    return 0;   // answered or changed meanwhile
                }

                $fresh->forceFill(['stage' => 'expired', 'answered_at' => now(), 'answer_note' => 'No answer by '.$fresh->valid_until->format('d-m-Y')])->save();
                $this->free($fresh);
                activity('upgrade_offers')->performedOn($fresh)->event('expired')->log('expired');

                return 1;
            }, 3);
        }

        return $count;
    }

    /**
     * An old machine of an accepted offer was collected: it leaves service as bought back.
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function collect(UpgradeOffer $offer, int $buybackId, string $on, string $note, User $actor): UpgradeOffer
    {
        $note = $this->note($note, 0, 300);
        $on = trim($on) === '' ? now()->toDateString() : trim($on);

        if (($parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $on)) === false || $parsed->format('Y-m-d') !== $on || $on > now()->toDateString()) {
            throw ValidationException::withMessages(['on' => 'Enter the day it was collected (not in the future).']);
        }

        return DB::transaction(function () use ($offer, $buybackId, $on, $note, $actor) {
            $fresh = $this->lock($offer);

            if ($fresh->stage !== 'accepted') {
                throw new FieldRuleException('Old machines are collected only on an accepted offer.');
            }

            $line = UpgradeOfferBuyback::query()->where('upgrade_offer_id', $fresh->getKey())->whereKey($buybackId)->lockForUpdate()->first()
                ?? throw new FieldRuleException('That machine is not on this offer.');

            if ($line->picked_up_on !== null) {
                throw new FieldRuleException('That machine was already collected on '.$line->picked_up_on->format('d-m-Y').'.');
            }

            if ($fresh->answered_at !== null && $on < $fresh->answered_at->toDateString()) {
                throw ValidationException::withMessages(['on' => 'It cannot be collected before the offer was accepted.']);
            }

            $machine = InstalledMachine::query()->findOrFail($line->installed_machine_id);
            $this->machines->markBoughtBack($machine, $on, $fresh->offer_number, $actor);
            $line->forceFill(['picked_up_on' => $on, 'picked_up_note' => $note, 'live_flag' => null, 'updated_by' => $actor->getKey()])->save();

            activity('upgrade_offers')->causedBy($actor)->performedOn($fresh)->event('collected')->withProperties(['machine' => $line->description, 'on' => $on])->log('collected');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * Put an accepted offer into the sales pipeline: an enquiry from the existing customer (a lead of the second kind, LeadService) with the new machines at the
     * offered rates. Once per offer.
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function makeEnquiry(UpgradeOffer $offer, User $actor): UpgradeOffer
    {
        return DB::transaction(function () use ($offer, $actor) {
            $fresh = $this->lock($offer);

            if ($fresh->stage !== 'accepted' || $fresh->lead_id !== null) {
                throw new FieldRuleException($fresh->lead_id !== null ? 'An enquiry was already made from this offer.' : 'An enquiry is made from an accepted offer.');
            }

            if (! $actor->can('lead.create')) {
                throw new FieldRuleException('You may not enter enquiries (leads): ask a salesperson to make it.');
            }

            $source = LeadSource::query()->where('code', 'OTHER')->value('id') ?? LeadSource::query()->orderBy('id')->value('id');
            $lead = app(LeadService::class)->create([
                'lead' => [
                    'location_id' => (string) $fresh->location_id, 'lead_date' => now()->toDateString(), 'lead_source_id' => (string) $source,
                    'customer_ledger_id' => (string) $fresh->customer_ledger_id, 'name' => '', 'mobile' => '', 'contact_person' => '', 'phone' => '', 'email' => '',
                    'address_line1' => '', 'address_line2' => '', 'city' => '', 'state_id' => '', 'district_id' => '', 'block_id' => '', 'pin_code' => '',
                    'requirement' => "Upgrade offer {$fresh->offer_number} accepted: new machines ₹".number_format((float) $fresh->grand_total, 2)
                        .(bccomp((string) $fresh->buyback_total, '0', 2) > 0 ? ', less buyback of the old machines ₹'.number_format((float) $fresh->buyback_total, 2) : ''),
                    'expected_value' => '', 'assigned_to' => '', 'remarks' => '', 'acknowledge_duplicate' => true,
                ],
                'interests' => $fresh->items()->get()->map(fn (UpgradeOfferItem $l) => [
                    'id' => '', 'item_id' => (string) $l->item_id, 'description' => '', 'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'),
                    'unit_id' => (string) $l->unit_id, 'expected_rate' => bcadd((string) $l->rate, '0', 2),
                ])->all(),
            ], $actor);

            $fresh->forceFill(['lead_id' => $lead->getKey(), 'updated_by' => $actor->getKey()])->save();
            activity('upgrade_offers')->causedBy($actor)->performedOn($fresh)->event('enquiry_made')->withProperties(['lead' => $lead->lead_number])->log('enquiry');

            return $fresh->refresh();
        }, 3);
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    private function lock(UpgradeOffer $offer): UpgradeOffer
    {
        return UpgradeOffer::query()->lockForUpdate()->findOrFail($offer->getKey());
    }

    /**
     * @param  list<string>  $from
     *
     * @throws FieldRuleException
     */
    private function end(UpgradeOffer $offer, string $to, array $from, string $reason, User $actor): UpgradeOffer
    {
        return DB::transaction(function () use ($offer, $to, $from, $reason, $actor) {
            $fresh = $this->lock($offer);

            if (! in_array($fresh->stage, $from, true)) {
                throw new FieldRuleException('This offer is '.mb_strtolower(UpgradeOffer::STAGES[$fresh->stage] ?? $fresh->stage).': it cannot be '.$to.'.');
            }

            if ($fresh->isPendingApproval()) {
                throw new FieldRuleException('This offer is waiting for approval: wait for the decision first.');
            }

            $fresh->forceFill(['stage' => $to, 'answered_at' => now(), 'answer_note' => $reason, 'updated_by' => $actor->getKey()])->save();
            $this->free($fresh);
            activity('upgrade_offers')->causedBy($actor)->performedOn($fresh)->event($to)->withProperties(['reason' => $reason])->log($to);

            return $fresh->refresh();
        }, 3);
    }

    /** The offer is over: its machines may go on another offer. */
    private function free(UpgradeOffer $offer): void
    {
        UpgradeOfferBuyback::query()->where('upgrade_offer_id', $offer->getKey())->whereNotNull('live_flag')->get()->each(fn (UpgradeOfferBuyback $b) => $b->forceFill(['live_flag' => null])->save());
    }

    /** @throws ValidationException */
    private function note(string $text, int $min, int $max = 500): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if (($min > 0 || $text !== '') && (mb_strlen($text) < $min || mb_strlen($text) > $max)) {
            throw ValidationException::withMessages(['note' => $min > 0 ? "Please say why ({$min} to {$max} characters)." : "At most {$max} characters."]);
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function writeLines(UpgradeOffer $offer, array $data, User $actor): void
    {
        foreach ($data['lines'] as $i => $l) {
            $rate = $l['rate'];

            if ($l['quote'] instanceof RateQuote && bccomp($l['rate'], $l['list_rate'], 4) !== 0) {
                $rate = $this->rates->recordOverride($l['quote'], $l['rate'], (string) $l['rate_reason'], $actor, $offer);   // audited on the rate
            }

            (new UpgradeOfferItem)->forceFill([
                'company_id' => (int) $offer->company_id, 'upgrade_offer_id' => $offer->getKey(), 'line_no' => $i + 1, 'item_id' => $l['item_id'], 'unit_id' => $l['unit_id'],
                'item_name' => $l['item_name'], 'quantity' => $l['quantity'], 'list_rate' => $l['list_rate'], 'rate' => $rate, 'rate_reason' => $l['rate_reason'],
                'gst_rate' => $l['gst_rate'], 'taxable' => $l['taxable'], 'tax' => $l['tax'], 'total' => $l['total'], 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ])->save();
        }

        if ($data['buybacks'] === []) {
            return;
        }

        // each machine on one live offer: lock the machines, then a locking read of their live places (the unique key is the backstop)
        $ids = array_column($data['buybacks'], 'installed_machine_id');
        InstalledMachine::query()->whereIn('id', $ids)->lockForUpdate()->get(['id']);
        $taken = UpgradeOfferBuyback::query()->whereIn('installed_machine_id', $ids)->where('live_flag', 1)->where('upgrade_offer_id', '!=', $offer->getKey())
            ->lockForUpdate()->pluck('upgrade_offer_id', 'installed_machine_id');

        foreach ($data['buybacks'] as $i => $b) {
            if ($taken->has($b['installed_machine_id'])) {
                throw ValidationException::withMessages(["buybacks.{$b['row']}.installed_machine_id" => 'This machine is already on offer '.DB::table('upgrade_offers')->where('id', $taken[$b['installed_machine_id']])->value('offer_number').'.']);
            }

            (new UpgradeOfferBuyback)->forceFill([
                'company_id' => (int) $offer->company_id, 'upgrade_offer_id' => $offer->getKey(), 'line_no' => $i + 1, 'installed_machine_id' => $b['installed_machine_id'],
                'description' => $b['description'], 'age_years' => $b['age_years'], 'condition' => $b['condition'], 'suggested_value' => $b['suggested_value'],
                'buyback_value' => $b['buyback_value'], 'value_reason' => $b['value_reason'], 'live_flag' => 1, 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{location_id: int, header: array<string, mixed>, lines: list<array<string, mixed>>, buybacks: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    private function validated(array $input, User $actor, ?UpgradeOffer $existing, bool $preview = false): array
    {
        $errors = [];
        $companyId = (int) $this->tenant->activeCompanyId();
        $today = now()->toDateString();

        // branch and its GST registration
        $locationId = is_numeric($input['location_id'] ?? null) ? (int) $input['location_id'] : 0;
        $location = Location::query()->whereKey($locationId)->where('status', 'active')->first();
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);
        $registration = null;

        if ($location === null || ($reach !== null && ! in_array($locationId, $reach, true))) {
            $errors['location_id'] = 'Choose a branch you work in.';
        } else {
            $registration = $this->registrations->forBranch($location);

            if ($registration['problem'] !== null) {
                $errors['location_id'] = $registration['problem'];
            } elseif (preg_match('/^\d{2}$/', $registration['state_code']) !== 1) {
                $errors['location_id'] = 'This branch has no GST state code: set it on the branch first.';
            }
        }

        // the customer, and where the goods go
        $customer = is_numeric($input['customer_ledger_id'] ?? null) ? $this->ledgers->usable((int) $input['customer_ledger_id'], LedgerType::Customer) : null;

        if ($customer === null) {
            $errors['customer_ledger_id'] = 'Choose an approved, active customer.';
        }

        $pos = trim((string) ($input['place_of_supply'] ?? ''));

        if (preg_match('/^\d{2}$/', $pos) !== 1 && $customer !== null) {
            $stateId = LedgerAddress::query()->where('ledger_id', $customer->getKey())->orderByDesc('is_default_billing')->orderBy('id')->value('state_id');
            $pos = $stateId === null ? '' : (string) State::query()->whereKey($stateId)->value('gst_code');
        }

        if (preg_match('/^\d{2}$/', $pos) !== 1 || State::query()->where('gst_code', $pos)->doesntExist()) {
            $errors['place_of_supply'] = 'Choose the state the machines go to (the place of supply).';
        }

        // who handles it
        $ownerId = $existing->owner_id ?? (int) $actor->getKey();

        if (($input['owner_id'] ?? '') !== '' && ($input['owner_id'] ?? null) !== null) {
            $owner = is_numeric($input['owner_id']) ? User::query()->whereKey((int) $input['owner_id'])->where('is_active', true)->first() : null;
            $ownerReach = $owner === null ? [] : $this->tenant->accessibleLocationIdsFor($owner, $companyId);

            if ($owner === null || ! $this->tenant->userCanAccessCompany($owner, $companyId) || ($ownerReach !== null && ! in_array($locationId, $ownerReach, true)) || ! $owner->can('upgrade_offer.edit')) {
                $errors['owner_id'] = 'Choose someone who works at this branch and makes upgrade offers.';
            } else {
                $ownerId = (int) $owner->getKey();
            }
        }

        // dates
        $offerDate = trim((string) ($input['offer_date'] ?? '')) === '' ? $today : trim((string) $input['offer_date']);
        $validUntil = trim((string) ($input['valid_until'] ?? ''));

        foreach (['offer_date' => $offerDate, 'valid_until' => $validUntil] as $field => $value) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                $errors[$field] = $field === 'valid_until' ? 'Say until when the offer is valid.' : 'Enter a valid date.';
            }
        }

        if (! isset($errors['offer_date']) && $offerDate > $today) {
            $errors['offer_date'] = 'The offer cannot be dated in the future.';
        }

        if (! isset($errors['offer_date']) && ! isset($errors['valid_until'])) {
            if ($validUntil < $offerDate) {
                $errors['valid_until'] = 'The offer cannot end before it is made.';
            } elseif ($validUntil > CarbonImmutable::parse($offerDate)->addDays(self::MAX_VALID_DAYS)->toDateString()) {
                $errors['valid_until'] = 'An offer is valid for at most '.self::MAX_VALID_DAYS.' days.';
            } elseif (! $preview && $validUntil < $today) {
                $errors['valid_until'] = 'The offer would already have run out.';
            }
        }

        $terms = trim((string) ($input['terms'] ?? ''));
        $remarks = trim((string) ($input['remarks'] ?? ''));

        if (mb_strlen($terms) > 3000) {
            $errors['terms'] = 'At most 3000 characters.';
        }

        if (mb_strlen($remarks) > 1000) {
            $errors['remarks'] = 'At most 1000 characters.';
        }

        $supply = TaxService::INTRA;

        if ($registration !== null && $registration['problem'] === null && preg_match('/^\d{2}$/', $registration['state_code']) === 1 && ! isset($errors['place_of_supply'])) {
            $supply = $this->tax->supplyType($registration['state_code'], $pos);
        }

        $on = isset($errors['offer_date']) ? CarbonImmutable::parse($today) : CarbonImmutable::parse($offerDate);
        [$lines, $lineErrors, $figures] = $location === null ? [[], [], []] : $this->priceLines((array) ($input['items'] ?? []), $location, $on, $supply, $actor);
        $errors += $lineErrors;

        if ($lines === [] && ! isset($lineErrors['items']) && $lineErrors === []) {
            $errors['items'] = 'Add the new machines on offer.';
        }

        [$buybacks, $buybackErrors] = $customer === null || $location === null ? [[], []]
            : $this->valueBuybacks((array) ($input['buybacks'] ?? []), (int) $customer->getKey(), $location, $on, $existing);
        $errors += $buybackErrors;

        $document = $this->tax->document($figures);
        $buybackTotal = array_reduce($buybacks, fn (string $sum, array $b) => bcadd($sum, $b['buyback_value'], 2), '0.00');

        if ($buybacks !== [] && bccomp($buybackTotal, $document['grand_total'], 2) > 0) {
            $errors['buybacks'] = 'The buyback (₹'.number_format((float) $buybackTotal, 2).') cannot be more than the new machines’ total (₹'.number_format((float) $document['grand_total'], 2).').';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'location_id' => $locationId,
            'header' => [
                'customer_ledger_id' => (int) $customer?->getKey(), 'customer_name' => (string) $customer?->name, 'owner_id' => $ownerId, 'offer_date' => $offerDate,
                'valid_until' => $validUntil, 'place_of_supply' => $pos, 'supply_type' => $supply, 'terms' => $terms === '' ? null : $terms, 'remarks' => $remarks === '' ? null : $remarks,
                'taxable_value' => $document['taxable'], 'tax_amount' => $document['tax'], 'grand_total' => $document['grand_total'], 'buyback_total' => $buybackTotal,
                'net_payable' => bcsub($document['grand_total'], $buybackTotal, 2),
            ],
            'lines' => $lines,
            'buybacks' => $buybacks,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $rows
     * @return array{0: list<array<string, mixed>>, 1: array<string, string>, 2: list<array<string, string>>}
     */
    private function priceLines(array $rows, Location $location, CarbonImmutable $on, string $supply, User $actor): array
    {
        $lines = [];
        $errors = [];
        $figures = [];
        $seen = [];
        $rows = array_values($rows);

        if (count($rows) > self::MAX_LINES) {
            $errors['items'] = 'An offer can have at most '.self::MAX_LINES.' new machines.';
        }

        foreach (array_slice($rows, 0, self::MAX_LINES) as $i => $row) {
            $row = (array) $row;
            $key = "items.$i";

            if (trim((string) ($row['item_id'] ?? '')) === '' && trim((string) ($row['quantity'] ?? '')) === '') {
                continue;   // an empty row the form left open
            }

            $item = is_numeric($row['item_id'] ?? null) ? $this->items->usable((int) $row['item_id']) : null;

            if ($item === null) {
                $errors["$key.item_id"] = 'Choose an approved, active item.';

                continue;
            }

            if (isset($seen[$item->getKey()])) {
                $errors["$key.item_id"] = 'This item is already on line '.$seen[$item->getKey()].'.';

                continue;
            }

            $seen[$item->getKey()] = $i + 1;
            $unit = is_numeric($row['unit_id'] ?? null) ? $this->unitOf($item, (int) $row['unit_id']) : null;
            $quantity = trim((string) ($row['quantity'] ?? ''));

            if ($unit === null) {
                $errors["$key.unit_id"] = 'Choose one of the units this item has.';

                continue;
            }

            if ($item->gst_rate === null) {
                $errors["$key.item_id"] = 'This item has no GST rate: set it on the item first.';

                continue;
            }

            if (preg_match('/^\d{1,12}(\.\d{1,3})?$/', $quantity) !== 1 || bccomp($quantity, '0', 3) <= 0) {
                $errors["$key.quantity"] = 'Enter a quantity greater than zero.';

                continue;
            }

            if (! $this->units->accepts($unit, $quantity)) {
                $errors["$key.quantity"] = "{$unit->name} cannot be split: enter a whole number.";

                continue;
            }

            try {
                $quote = $this->rates->getRate($item, $location, $unit, $on);
            } catch (RateNotFoundException $e) {
                $errors["$key.item_id"] = $e->getMessage();

                continue;
            }

            $listRate = bcadd($quote->rate, '0', 4);
            $typed = trim((string) ($row['rate'] ?? ''));
            $reason = trim((string) preg_replace('/\s+/u', ' ', (string) ($row['rate_reason'] ?? '')));
            $rate = $listRate;

            if ($typed !== '' && (preg_match('/^\d{1,11}(\.\d{1,4})?$/', $typed) !== 1 || bccomp($typed, '0', 4) <= 0)) {
                $errors["$key.rate"] = 'Enter the offered rate in rupees, or leave it blank for the list rate.';

                continue;
            }

            if ($typed !== '' && bccomp($typed, $listRate, 4) !== 0) {
                if (! $actor->can('rate.override')) {
                    $errors["$key.rate"] = 'The list rate is ₹'.number_format((float) $listRate, 2).': changing it needs the right to override rates.';

                    continue;
                }

                if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
                    $errors["$key.rate_reason"] = 'Say why the rate differs from the list rate (3 to 500 characters).';

                    continue;
                }

                $rate = bcadd($typed, '0', 4);
            }

            $quantity = bcadd($quantity, '0', 3);
            $gst = bcadd((string) $item->gst_rate, '0', 2);
            $line = $this->tax->line($quantity, $rate, '0', $gst, $supply);
            $figures[] = $line;
            $lines[] = [
                'item_id' => $item->getKey(), 'unit_id' => $unit->getKey(), 'item_name' => $item->name, 'label' => trim($item->code.' · '.$item->name), 'quantity' => $quantity,
                'list_rate' => $listRate, 'rate' => $rate, 'rate_reason' => bccomp($rate, $listRate, 4) === 0 ? null : $reason, 'quote' => $quote, 'gst_rate' => $gst,
                'taxable' => $line['taxable'], 'tax' => $line['tax'], 'total' => $line['total'],
            ];
        }

        return [$lines, $errors, $figures];
    }

    /**
     * @param  array<int|string, mixed>  $rows
     * @return array{0: list<array<string, mixed>>, 1: array<string, string>}
     */
    private function valueBuybacks(array $rows, int $customerId, Location $location, CarbonImmutable $on, ?UpgradeOffer $existing): array
    {
        $buybacks = [];
        $errors = [];
        $seen = [];

        foreach (array_values($rows) as $i => $row) {
            $row = (array) $row;
            $key = "buybacks.$i";

            if (trim((string) ($row['installed_machine_id'] ?? '')) === '') {
                continue;
            }

            $machine = is_numeric($row['installed_machine_id']) ? InstalledMachine::query()->find((int) $row['installed_machine_id']) : null;

            if ($machine === null || $machine->customer_ledger_id !== $customerId) {
                $errors["$key.installed_machine_id"] = 'Choose a machine of this customer.';

                continue;
            }

            if (! $machine->inService()) {
                $errors["$key.installed_machine_id"] = 'This machine has left service.';

                continue;
            }

            if (isset($seen[$machine->getKey()])) {
                $errors["$key.installed_machine_id"] = 'This machine is already on the list.';

                continue;
            }

            $seen[$machine->getKey()] = true;

            if (($other = $this->machines->liveOffer($machine, $existing?->getKey())) !== null) {
                $errors["$key.installed_machine_id"] = "This machine is already on offer {$other}.";

                continue;
            }

            $condition = (string) ($row['condition'] ?? '');

            if (! array_key_exists($condition, UpgradeOfferBuyback::CONDITIONS)) {
                $errors["$key.condition"] = 'Say what condition it is in.';

                continue;
            }

            $suggestion = $this->valuer->suggest($machine, $condition, $on, (int) $location->getKey());
            $typed = trim((string) ($row['buyback_value'] ?? ''));
            $reason = trim((string) preg_replace('/\s+/u', ' ', (string) ($row['value_reason'] ?? '')));

            if ($typed === '' && $suggestion['value'] === null) {
                $errors["$key.buyback_value"] = 'No value can be suggested (no price paid and no list rate): type one and say why.';

                continue;
            }

            if ($typed !== '' && (preg_match('/^\d{1,13}(\.\d{1,2})?$/', $typed) !== 1 || bccomp($typed, '0', 2) <= 0)) {
                $errors["$key.buyback_value"] = 'Enter the buyback value in rupees, or leave it blank for the suggestion.';

                continue;
            }

            $value = $typed === '' ? (string) $suggestion['value'] : bcadd($typed, '0', 2);

            if (($suggestion['value'] === null || bccomp($value, (string) $suggestion['value'], 2) > 0) && (mb_strlen($reason) < 10 || mb_strlen($reason) > 500)) {
                $errors["$key.value_reason"] = 'A value above the suggestion'.($suggestion['value'] === null ? '' : ' (₹'.number_format((float) $suggestion['value'], 2).')').' needs a reason (10 to 500 characters).';

                continue;
            }

            $buybacks[] = [
                'row' => $i, 'installed_machine_id' => (int) $machine->getKey(), 'description' => mb_substr($machine->label(), 0, 300), 'age_years' => $machine->ageYears($on),
                'condition' => $condition, 'suggested_value' => $suggestion['value'], 'suggestion' => $suggestion, 'buyback_value' => $value,
                'value_reason' => $reason === '' ? null : $reason,
            ];
        }

        return [$buybacks, $errors];
    }

    private function unitOf(Item $item, int $unitId): ?Unit
    {
        if ($unitId === (int) $item->base_unit_id) {
            return $item->baseUnit;
        }

        return $item->uoms->firstWhere('unit_id', $unitId)?->unit;
    }
}
