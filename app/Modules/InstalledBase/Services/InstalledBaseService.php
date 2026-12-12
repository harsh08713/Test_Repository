<?php

namespace App\Modules\InstalledBase\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Models\UpgradeOfferBuyback;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Models\Scopes\LocationScope;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The installed base — the one door for installed machines (HC2).
 *
 * A machine is recorded for **an approved customer** at **a branch the person works in**: what it is (one of our products, or another make typed in), make and
 * model, serial number (unique for the same product or make), where it stands, when it was installed (not in the future), what was paid for it, its warranty
 * and its AMC / CMC cover. It is marked **not working** or **in use** again, or **retired** as replaced or scrapped (a note); **bought back** happens only when
 * an accepted upgrade offer's machine is collected (UpgradeOfferService). A machine on a live upgrade offer cannot change customer or be retired.
 *
 * Input: ['location_id', 'customer_ledger_id', 'item_id', 'description', 'make', 'model', 'serial_no', 'supplied_by_us', 'department', 'installed_on',
 *         'purchase_value', 'warranty_until', 'cover_kind', 'cover_until', 'remarks']
 */
final class InstalledBaseService
{
    public function __construct(private readonly TenantContext $tenant, private readonly LedgerLookup $ledgers) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function save(?InstalledMachine $machine, array $input, User $actor): InstalledMachine
    {
        return DB::transaction(function () use ($machine, $input, $actor) {
            $fresh = $machine === null ? null : InstalledMachine::query()->lockForUpdate()->findOrFail($machine->getKey());

            if ($fresh !== null && ! $fresh->inService()) {
                throw new FieldRuleException('This machine has left service: it no longer changes.');
            }

            $data = $this->validated($input, $actor, $fresh);

            if ($fresh !== null && $fresh->customer_ledger_id !== $data['customer_ledger_id'] && ($offer = $this->liveOffer($fresh)) !== null) {
                throw ValidationException::withMessages(['customer_ledger_id' => "This machine is on upgrade offer {$offer}: it cannot move to another customer while that offer is live."]);
            }

            $target = $fresh ?? new InstalledMachine;
            $target->forceFill($data + ['updated_by' => $actor->getKey()] + ($fresh === null ? ['company_id' => (int) $this->tenant->activeCompanyId(), 'created_by' => $actor->getKey()] : []));
            $target->save();

            activity('installed_base')->causedBy($actor)->performedOn($target)->event($fresh === null ? 'created' : 'updated')
                ->withProperties(['customer_ledger_id' => $target->customer_ledger_id, 'serial_no' => $target->serial_no])->log($fresh === null ? 'created' : 'updated');

            return $target->refresh();
        }, 3);
    }

    /**
     * Mark a machine not working, in use again, or retire it as replaced or scrapped (with a note, on a day not in the future).
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function setState(InstalledMachine $machine, string $state, string $note, ?string $on, User $actor): InstalledMachine
    {
        if (! in_array($state, ['in_use', 'not_working', 'replaced', 'scrapped'], true)) {
            throw new FieldRuleException('A machine is bought back only through an accepted upgrade offer.');
        }

        $note = trim((string) preg_replace('/\s+/u', ' ', $note));
        $retiring = in_array($state, ['replaced', 'scrapped'], true);
        $on = trim((string) $on) === '' ? now()->toDateString() : trim((string) $on);

        if ($retiring && (mb_strlen($note) < 3 || mb_strlen($note) > 300)) {
            throw ValidationException::withMessages(['note' => 'Please say what happened to it (3 to 300 characters).']);
        }

        if (($parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $on)) === false || $parsed->format('Y-m-d') !== $on || $on > now()->toDateString()) {
            throw ValidationException::withMessages(['on' => 'Enter a date that is not in the future.']);
        }

        return DB::transaction(function () use ($machine, $state, $note, $on, $retiring, $actor) {
            $fresh = InstalledMachine::query()->lockForUpdate()->findOrFail($machine->getKey());

            if (! $fresh->inService()) {
                throw new FieldRuleException('This machine has left service: it no longer changes.');
            }

            if ($retiring && ($offer = $this->liveOffer($fresh)) !== null) {
                throw new FieldRuleException("This machine is on upgrade offer {$offer}: settle that offer first.");
            }

            if ($retiring && $on < $fresh->installed_on->toDateString()) {
                throw ValidationException::withMessages(['on' => 'It cannot leave service before it was installed.']);
            }

            $fresh->forceFill(['state' => $state, 'updated_by' => $actor->getKey()] + ($retiring ? ['retired_on' => $on, 'retired_note' => $note] : []))->save();
            activity('installed_base')->causedBy($actor)->performedOn($fresh)->event('state_'.$state)->withProperties(['note' => $note === '' ? null : $note])->log('state');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * The machine is collected under an accepted upgrade offer: it leaves service as bought back. Called only by UpgradeOfferService, inside its transaction
     * and under the offer's row lock.
     */
    public function markBoughtBack(InstalledMachine $machine, string $on, string $offerNumber, User $actor): void
    {
        $fresh = InstalledMachine::query()->lockForUpdate()->findOrFail($machine->getKey());

        if (! $fresh->inService()) {
            throw new FieldRuleException('This machine has already left service.');
        }

        $fresh->forceFill(['state' => 'bought_back', 'retired_on' => $on, 'retired_note' => "Bought back on upgrade offer {$offerNumber}", 'updated_by' => $actor->getKey()])->save();
        activity('installed_base')->causedBy($actor)->performedOn($fresh)->event('bought_back')->withProperties(['offer' => $offerNumber])->log('state');
    }

    /** The number of the live offer this machine is on, or null. */
    public function liveOffer(InstalledMachine $machine, ?int $exceptOfferId = null): ?string
    {
        $offerId = UpgradeOfferBuyback::query()->where('installed_machine_id', $machine->getKey())->where('live_flag', 1)
            ->when($exceptOfferId !== null, fn ($q) => $q->where('upgrade_offer_id', '!=', $exceptOfferId))->lockForUpdate()->value('upgrade_offer_id');

        return $offerId === null ? null : (string) DB::table('upgrade_offers')->where('id', $offerId)->value('offer_number');
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validated(array $input, User $actor, ?InstalledMachine $existing): array
    {
        $errors = [];
        $companyId = (int) $this->tenant->activeCompanyId();
        $today = now()->toDateString();

        $locationId = is_numeric($input['location_id'] ?? null) ? (int) $input['location_id'] : 0;
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if (Location::query()->whereKey($locationId)->where('status', 'active')->doesntExist() || ($reach !== null && ! in_array($locationId, $reach, true))) {
            $errors['location_id'] = 'Choose a branch you work in.';
        }

        $customer = is_numeric($input['customer_ledger_id'] ?? null) ? $this->ledgers->usable((int) $input['customer_ledger_id'], LedgerType::Customer) : null;

        if ($customer === null && ! ($existing !== null && (string) ($input['customer_ledger_id'] ?? '') === (string) $existing->customer_ledger_id)) {
            $errors['customer_ledger_id'] = 'Choose an approved, active customer.';
        }

        // ours: an approved product of the company (it may since have been switched off); else a make typed in
        $item = null;

        if (($input['item_id'] ?? '') !== '' && ($input['item_id'] ?? null) !== null) {
            $item = is_numeric($input['item_id']) ? Item::query()->where('approval_status', 'approved')->find((int) $input['item_id']) : null;

            if ($item === null) {
                $errors['item_id'] = 'Choose one of our approved products, or leave it blank for another make.';
            }
        }

        $text = function (string $field, int $max, int $min = 0) use ($input, &$errors): ?string {
            $value = trim((string) preg_replace('/\s+/u', ' ', (string) ($input[$field] ?? '')));

            if (($min > 0 || $value !== '') && (mb_strlen($value) < $min || mb_strlen($value) > $max)) {
                $errors[$field] = $min > 0 ? "Between {$min} and {$max} characters." : "At most {$max} characters.";
            }

            return $value === '' ? null : $value;
        };

        $description = $text('description', 200) ?? $item?->name;

        if ($description === null || mb_strlen($description) < 3) {
            $errors['description'] = 'Say what the machine is (3 to 200 characters), or choose our product.';
        }

        $make = $text('make', 80);
        $model = $text('model', 80);
        $serial = $text('serial_no', 80);
        $department = $text('department', 120);
        $remarks = trim((string) ($input['remarks'] ?? ''));

        if (mb_strlen($remarks) > 1000) {
            $errors['remarks'] = 'At most 1000 characters.';
        }

        $date = function (string $field, bool $required, string $message) use ($input, &$errors): ?string {
            $value = trim((string) ($input[$field] ?? ''));

            if ($value === '') {
                $required && ($errors[$field] = $message);

                return null;
            }

            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                $errors[$field] = 'Enter a valid date.';

                return null;
            }

            return $value;
        };

        $installed = $date('installed_on', true, 'Say when it was installed.');
        $warranty = $date('warranty_until', false, '');
        $coverKind = (string) ($input['cover_kind'] ?? 'none');
        $coverUntil = $date('cover_until', $coverKind !== 'none', 'Say until when the contract covers it.');

        if ($installed !== null && $installed > $today) {
            $errors['installed_on'] = 'It cannot have been installed in the future.';
        }

        if ($installed !== null && $warranty !== null && $warranty < $installed) {
            $errors['warranty_until'] = 'The warranty cannot end before it was installed.';
        }

        if (! array_key_exists($coverKind, InstalledMachine::COVER_KINDS)) {
            $errors['cover_kind'] = 'Choose no contract, AMC or CMC.';
        } elseif ($coverKind === 'none') {
            $coverUntil = null;
        } elseif ($installed !== null && $coverUntil !== null && $coverUntil < $installed) {
            $errors['cover_until'] = 'The contract cannot end before it was installed.';
        }

        $value = trim((string) ($input['purchase_value'] ?? ''));

        if ($value !== '' && preg_match('/^\d{1,13}(\.\d{1,2})?$/', $value) !== 1) {
            $errors['purchase_value'] = 'Enter what was paid, in rupees (or leave it blank).';
        }

        // the same serial number of the same product (or make) is the same machine
        if ($serial !== null && ! isset($errors['item_id'])) {
            $twin = InstalledMachine::withoutGlobalScopes([LocationScope::class])->whereRaw('LOWER(serial_no) = ?', [mb_strtolower($serial)])
                ->when($item !== null, fn ($q) => $q->where('item_id', $item->getKey()), fn ($q) => $q->whereNull('item_id')->whereRaw('LOWER(COALESCE(make, \'\')) = ?', [mb_strtolower((string) $make)]))
                ->when($existing !== null, fn ($q) => $q->whereKeyNot($existing->getKey()))->first(['id', 'customer_ledger_id']);

            if ($twin !== null) {
                $errors['serial_no'] = 'A machine with this serial number of the same product is already recorded (#'.$twin->id.').';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'location_id' => $locationId, 'customer_ledger_id' => (int) ($customer?->getKey() ?? $existing?->customer_ledger_id), 'item_id' => $item?->getKey(),
            'description' => $description, 'make' => $make, 'model' => $model, 'serial_no' => $serial, 'supplied_by_us' => filter_var($input['supplied_by_us'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'department' => $department, 'installed_on' => $installed, 'purchase_value' => $value === '' ? null : bcadd($value, '0', 2), 'warranty_until' => $warranty,
            'cover_kind' => $coverKind, 'cover_until' => $coverUntil, 'remarks' => $remarks === '' ? null : $remarks,
        ];
    }
}
