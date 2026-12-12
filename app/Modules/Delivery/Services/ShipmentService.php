<?php

namespace App\Modules\Delivery\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Delivery\Models\Carrier;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Models\ShipmentEvent;
use App\Modules\Masters\Models\State;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\NumberSeriesService;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Shipments — the one door for their data and their progress.
 *
 * **Booking** (`create`): a shipment is made of an **issued invoice** the person may ship (ShipmentAccess::ships), at the invoice's branch: the ship-to address and
 * contact start as the invoice's copies and may be corrected, the carrier is an active one of the company, the tracking number (AWB / docket / LR) is never on two
 * live shipments of the same carrier, our own vehicle may name its delivery person (an active user of the company who holds `shipment.deliver`), and the date
 * delivery is promised by is fixed (on time is measured against it). An invoice may go in several shipments.
 *
 * **Progress** (`track`): one step at a time — dispatched, in transit, out for delivery, delivery attempt failed, delivered, returned or lost — written as an event
 * and, under the shipment's row lock, moving where it stands: never back a step, never earlier than the last step, and nothing after it is finished. A handed-over
 * carrier needs its tracking number before the goods leave. Delivered by our own staff (or collected) records who received it; a phone may send its position at
 * the customer's place. The same entry key twice records once. Nothing here moves stock.
 *
 * Booking input: ['carrier_id', 'tracking_number', 'vehicle_number', 'driver_user_id', 'driver_name', 'driver_phone', 'packages', 'weight_kg', 'declared_value',
 *   'freight_amount', 'promised_by', 'contact_name', 'contact_phone', 'address_line1', 'address_line2', 'city', 'pin_code', 'state_name', 'remarks'].
 * Progress input: ['status', 'occurred_at', 'location', 'remarks', 'received_by', 'latitude', 'longitude', 'accuracy_m', 'entry_key'].
 */
final class ShipmentService
{
    /** Steps the office records. */
    public const STEPS = ['dispatched', 'in_transit', 'out_for_delivery', 'failed_attempt', 'delivered', 'returned', 'lost'];

    /** Steps our own delivery person records from the phone (returned and lost are the office's to say). */
    public const DRIVER_STEPS = ['dispatched', 'out_for_delivery', 'failed_attempt', 'delivered'];

    public const MAX_PER_INVOICE = 20;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSeriesService $numbers,
        private readonly ShipmentAccess $access,
    ) {}

    /**
     * What a new shipment of this invoice starts with: its ship-to address (else its billing address), contact and value, and a promise a few days ahead.
     *
     * @return array<string, string>
     */
    public function defaultsFor(SalesInvoice $invoice): array
    {
        $ship = trim((string) $invoice->ship_line1) !== '';

        return [
            'contact_name' => (string) $invoice->contact_person, 'contact_phone' => (string) $invoice->mobile,
            'address_line1' => (string) ($ship ? $invoice->ship_line1 : $invoice->bill_line1), 'address_line2' => (string) ($ship ? $invoice->ship_line2 : $invoice->bill_line2),
            'city' => (string) ($ship ? $invoice->ship_city : $invoice->bill_city), 'pin_code' => (string) ($ship ? $invoice->ship_pin_code : $invoice->bill_pin_code),
            'state_name' => (string) State::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($invoice->place_of_supply_state_id)->value('name'),
            'declared_value' => bcadd((string) $invoice->grand_total, '0', 2), 'packages' => '1', 'promised_by' => now()->addDays(3)->toDateString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function create(SalesInvoice $invoice, array $input, User $actor): Shipment
    {
        return DB::transaction(function () use ($invoice, $input, $actor) {
            $number = $this->numbers->next(DocumentType::Shipment, (int) $invoice->location_id, now()->startOfDay());   // the number first: requests queue on the series
            $fresh = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->getKey());   // other bookings of the same invoice queue here

            if ($fresh->isCancelled()) {
                throw new FieldRuleException('This invoice has been cancelled: nothing is sent on it.');
            }

            if (! $this->access->ships($actor, $fresh)) {
                throw new FieldRuleException('You cannot send the goods of this invoice.');
            }

            $this->assertBranch((int) $fresh->location_id, (int) $fresh->company_id, $actor);

            if (Shipment::query()->where('sales_invoice_id', $fresh->getKey())->count() >= self::MAX_PER_INVOICE) {
                throw new FieldRuleException('An invoice can go in at most '.self::MAX_PER_INVOICE.' shipments.');
            }

            $data = $this->validated($input, $fresh, null);
            $shipment = new Shipment;
            $shipment->forceFill([
                'company_id' => (int) $fresh->company_id, 'location_id' => (int) $fresh->location_id, 'shipment_number' => $number, 'sales_invoice_id' => $fresh->getKey(),
                'customer_ledger_id' => $fresh->customer_ledger_id, 'customer_name' => $fresh->party_name, 'status' => 'booked', 'status_at' => now(),
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $data);
            $this->save($shipment);

            $this->writeEvent($shipment, ['status' => 'booked', 'occurred_at' => now(), 'source' => 'screen', 'remarks' => null], $actor);

            activity('shipments')->causedBy($actor)->performedOn($shipment)->event('booked')
                ->withProperties(['invoice' => $fresh->invoice_number, 'carrier' => $shipment->carrier_id, 'tracking' => $shipment->tracking_number])->log('booked');

            return $shipment->refresh();
        }, 3);
    }

    /**
     * Correct a shipment that has not left yet.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function update(Shipment $shipment, array $input, User $actor): Shipment
    {
        return DB::transaction(function () use ($shipment, $input, $actor) {
            $fresh = $this->lock($shipment, $actor);

            if (! $fresh->isBooked()) {
                throw new FieldRuleException('This shipment has left (or is finished): only its progress is recorded now.');
            }

            $invoice = SalesInvoice::query()->findOrFail($fresh->sales_invoice_id);
            $fresh->forceFill(['updated_by' => $actor->getKey()] + $this->validated($input, $invoice, $fresh));
            $this->save($fresh);

            activity('shipments')->causedBy($actor)->performedOn($fresh)->event('updated')->withProperties(['changed' => array_keys($fresh->getChanges())])->log('updated');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function cancel(Shipment $shipment, string $reason, User $actor): Shipment
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 300) {
            throw ValidationException::withMessages(['reason' => 'Say why the shipment is cancelled (3 to 300 characters).']);
        }

        return DB::transaction(function () use ($shipment, $reason, $actor) {
            $fresh = $this->lock($shipment, $actor);

            if (! $fresh->isBooked()) {
                throw new FieldRuleException('Only a shipment that has not left can be cancelled. Record that it came back instead.');
            }

            $fresh->forceFill(['status' => 'cancelled', 'status_at' => now(), 'cancel_reason' => $reason, 'updated_by' => $actor->getKey()])->save();
            $this->writeEvent($fresh, ['status' => 'cancelled', 'occurred_at' => now(), 'source' => 'screen', 'remarks' => $reason], $actor);

            activity('shipments')->causedBy($actor)->performedOn($fresh)->event('cancelled')->withProperties(['reason' => $reason])->log('cancelled');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * Record one step of the journey. `$source` is `screen` (a page) or `app` (the phone API).
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     * @throws FieldRuleException
     */
    public function track(Shipment $shipment, array $input, User $actor, string $source = 'screen'): Shipment
    {
        $key = trim((string) ($input['entry_key'] ?? ''));

        if ($key !== '' && preg_match('/^[A-Za-z0-9-]{8,40}$/', $key) !== 1) {
            throw ValidationException::withMessages(['entry_key' => 'Open the form again and record the step.']);
        }

        return DB::transaction(function () use ($shipment, $input, $actor, $source, $key) {
            $fresh = $this->lock($shipment, $actor);

            if ($key !== '' && ShipmentEvent::query()->where('shipment_id', $fresh->getKey())->where('entry_key', $key)->exists()) {
                return $fresh;   // this press was recorded already
            }

            if ($fresh->isFinished()) {
                throw new FieldRuleException("This shipment is {$fresh->statusLabel()}: nothing more is recorded on it.");
            }

            if (Gate::forUser($actor)->denies('track', $fresh)) {
                throw new FieldRuleException('You cannot record the progress of this shipment.');
            }

            // the office (edit + an office view right) records every step; our own delivery person only the steps of a delivery
            $office = $actor->can('shipment.edit') && ($actor->can('shipment.view') || $actor->can('shipment.view_all')) && Gate::forUser($actor)->allows('view', $fresh);
            $step = $this->validatedStep($input, $fresh, $office ? self::STEPS : self::DRIVER_STEPS, $source);
            $at = $step['occurred_at'];

            $changes = ['status' => $step['status'], 'status_at' => $at, 'updated_by' => $actor->getKey()];

            if ($fresh->dispatched_at === null) {
                $changes['dispatched_at'] = $at;   // whatever the first step after booking is, the goods have left by then
            }

            if ($step['status'] === 'delivered') {
                $changes += [
                    'delivered_at' => $at, 'received_by' => $step['received_by'],
                    'delivery_latitude' => $step['latitude'], 'delivery_longitude' => $step['longitude'], 'delivery_accuracy_m' => $step['accuracy_m'],
                ];
            }

            $fresh->forceFill($changes)->save();
            $this->writeEvent($fresh, ['source' => $source, 'entry_key' => $key === '' ? null : $key] + $step, $actor);

            activity('shipments')->causedBy($actor)->performedOn($fresh)->event($step['status'])->withProperties(['at' => $at->toDateTimeString(), 'location' => $step['location'], 'source' => $source])->log($step['status']);

            return $fresh->refresh();
        }, 3);
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validated(array $input, SalesInvoice $invoice, ?Shipment $editing): array
    {
        $errors = [];
        $companyId = (int) $invoice->company_id;

        // carrier and how it is followed
        $carrier = is_numeric($input['carrier_id'] ?? null) ? Carrier::query()->whereKey((int) $input['carrier_id'])->where('status', 'active')->first() : null;
        $tracking = (string) preg_replace('/\s+/', '', (string) ($input['tracking_number'] ?? ''));
        $vehicle = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($input['vehicle_number'] ?? '')));
        $driverName = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['driver_name'] ?? '')));
        $driverPhone = $this->phone((string) ($input['driver_phone'] ?? ''));
        $driverId = null;

        if ($carrier === null) {
            $errors['carrier_id'] = 'Choose an active carrier (or our own vehicle, or the customer collecting).';
        }

        if ($tracking !== '' && preg_match('#^[A-Za-z0-9/-]{4,60}$#', $tracking) !== 1) {
            $errors['tracking_number'] = 'A tracking number has 4 to 60 letters, digits, “-” or “/”.';
        } elseif ($tracking !== '' && $carrier !== null) {
            $taken = Shipment::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->where('carrier_id', $carrier->getKey())->where('tracking_number', $tracking)
                ->where('status', '<>', 'cancelled')->when($editing !== null, fn ($q) => $q->whereKeyNot($editing->getKey()))->value('shipment_number');

            if ($taken !== null) {
                $errors['tracking_number'] = "This tracking number is already on shipment {$taken}.";
            }
        }

        if ($vehicle !== '' && preg_match('/^[A-Z0-9]{4,15}$/', $vehicle) !== 1) {
            $errors['vehicle_number'] = 'A vehicle number has 4 to 15 letters and digits.';
        }

        if (mb_strlen($driverName) > 100) {
            $errors['driver_name'] = 'The name can be at most 100 characters.';
        }

        if ($driverPhone === false) {
            $errors['driver_phone'] = 'Enter a phone number (6 to 15 digits), or leave it blank.';
        }

        $rawDriver = trim((string) ($input['driver_user_id'] ?? ''));

        if ($rawDriver !== '') {
            $driver = ctype_digit($rawDriver) ? User::query()->whereKey((int) $rawDriver)->where('is_active', true)->first() : null;

            if ($driver === null || ! $this->tenant->userCanAccessCompany($driver, $companyId) || ! $driver->can('shipment.deliver')) {
                $errors['driver_user_id'] = 'Choose an active person of the company who delivers (shipment.deliver), or type the driver’s name.';
            } elseif ($carrier !== null && $carrier->kind !== 'own_fleet') {
                $errors['driver_user_id'] = 'Only our own vehicle has one of our people delivering.';
            } else {
                $driverId = (int) $driver->getKey();
                $driverName = $driverName === '' ? $driver->name : $driverName;
            }
        }

        // what goes
        $packages = trim((string) ($input['packages'] ?? '1'));
        $weight = trim((string) ($input['weight_kg'] ?? ''));
        $value = trim((string) ($input['declared_value'] ?? ''));
        $freight = trim((string) ($input['freight_amount'] ?? ''));

        if (! ctype_digit($packages) || (int) $packages < 1 || (int) $packages > 9999) {
            $errors['packages'] = 'Enter the number of packages (1 to 9999).';
        }

        if ($weight !== '' && (preg_match('/^\d{1,7}(\.\d{1,3})?$/', $weight) !== 1 || bccomp($weight, '0', 3) <= 0)) {
            $errors['weight_kg'] = 'Enter the weight in kg (up to 3 decimals), or leave it blank.';
        }

        $value = $value === '' ? (string) $invoice->grand_total : $value;

        if (preg_match('/^\d{1,13}(\.\d{1,2})?$/', $value) !== 1) {
            $errors['declared_value'] = 'Enter the value of the goods (rupees, up to 2 decimals).';
        }

        if ($freight !== '' && preg_match('/^\d{1,13}(\.\d{1,2})?$/', $freight) !== 1) {
            $errors['freight_amount'] = 'Enter the freight in rupees (up to 2 decimals), or leave it blank.';
        }

        // when it is promised by
        $promised = trim((string) ($input['promised_by'] ?? ''));
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $promised);

        if ($parsed === false || $parsed->format('Y-m-d') !== $promised) {
            $errors['promised_by'] = 'Say by when delivery was promised.';
        } elseif ($promised < $invoice->invoice_date->toDateString() || $promised > $invoice->invoice_date->copy()->addDays(180)->toDateString()) {
            $errors['promised_by'] = 'The promised date must be from the invoice date to 180 days after it.';
        }

        // where it goes
        $contactName = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['contact_name'] ?? '')));
        $contactPhone = $this->phone((string) ($input['contact_phone'] ?? ''));
        $line1 = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['address_line1'] ?? '')));
        $line2 = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['address_line2'] ?? '')));
        $city = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['city'] ?? '')));
        $pin = (string) preg_replace('/\D/', '', (string) ($input['pin_code'] ?? ''));
        $state = trim((string) ($input['state_name'] ?? ''));
        $remarks = trim((string) ($input['remarks'] ?? ''));

        if (mb_strlen($contactName) > 150) {
            $errors['contact_name'] = 'The name can be at most 150 characters.';
        }

        if ($contactPhone === false) {
            $errors['contact_phone'] = 'Enter a phone number (6 to 15 digits), or leave it blank.';
        }

        if (mb_strlen($line1) < 3 || mb_strlen($line1) > 200) {
            $errors['address_line1'] = 'Enter the delivery address (3 to 200 characters).';
        }

        if (mb_strlen($line2) > 200) {
            $errors['address_line2'] = 'The second line can be at most 200 characters.';
        }

        if (mb_strlen($city) < 2 || mb_strlen($city) > 100) {
            $errors['city'] = 'Enter the city or town.';
        }

        if (preg_match('/^[1-9]\d{5}$/', $pin) !== 1) {
            $errors['pin_code'] = 'Enter the six-digit PIN code.';
        }

        if (mb_strlen($state) > 100) {
            $errors['state_name'] = 'The state can be at most 100 characters.';
        }

        if (mb_strlen($remarks) > 1000) {
            $errors['remarks'] = 'Notes can be at most 1000 characters.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $own = $carrier->kind === 'own_fleet';

        return [
            'carrier_id' => (int) $carrier->getKey(), 'tracking_number' => $tracking === '' ? null : $tracking,
            'vehicle_number' => $vehicle === '' ? null : $vehicle, 'driver_user_id' => $own ? $driverId : null,
            'driver_name' => $driverName === '' ? null : $driverName, 'driver_phone' => $driverPhone === '' ? null : $driverPhone,
            'packages' => (int) $packages, 'weight_kg' => $weight === '' ? null : $weight, 'declared_value' => bcadd($value, '0', 2), 'freight_amount' => $freight === '' ? null : bcadd($freight, '0', 2),
            'promised_by' => $promised, 'contact_name' => $contactName === '' ? null : $contactName, 'contact_phone' => $contactPhone === '' ? null : $contactPhone,
            'address_line1' => $line1, 'address_line2' => $line2 === '' ? null : $line2, 'city' => $city, 'pin_code' => $pin, 'state_name' => $state === '' ? null : $state,
            'remarks' => $remarks === '' ? null : $remarks,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     * @return array{status: string, occurred_at: CarbonImmutable, location: string|null, remarks: string|null, received_by: string|null, latitude: string|null, longitude: string|null, accuracy_m: int|null}
     *
     * @throws ValidationException
     */
    private function validatedStep(array $input, Shipment $shipment, array $allowed, string $source): array
    {
        $errors = [];
        $status = (string) ($input['status'] ?? '');
        $carrier = Carrier::query()->find($shipment->carrier_id);

        if (! in_array($status, $allowed, true)) {
            $errors['status'] = 'Choose what happened.';
        } elseif (Shipment::RANK[$status] < Shipment::RANK[$shipment->status]) {
            $errors['status'] = "It is already {$shipment->statusLabel()}: a shipment does not go back a step.";
        } elseif ($shipment->isBooked() && $carrier?->isTracked() && $shipment->tracking_number === null) {
            $errors['status'] = 'Enter the carrier’s tracking number (AWB, docket or LR) before the goods leave.';
        }

        // when: now, unless it happened earlier; never in the future, never before the last step
        $raw = trim((string) ($input['occurred_at'] ?? ''));
        $at = CarbonImmutable::now()->startOfMinute();

        if ($raw !== '') {
            try {
                $at = CarbonImmutable::parse($raw)->setTimezone(config('app.timezone'))->startOfMinute();
            } catch (\Throwable) {
                $errors['occurred_at'] = 'Enter when it happened.';
            }
        }

        if (! isset($errors['occurred_at'])) {
            if ($at->greaterThan(now()->addMinutes(5))) {
                $errors['occurred_at'] = 'It cannot have happened in the future.';
            } elseif ($at->lessThan($shipment->status_at->copy()->startOfMinute())) {
                $errors['occurred_at'] = 'It cannot be earlier than the last step ('.$shipment->status_at->format('d-m-Y H:i').').';
            }
        }

        $location = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['location'] ?? '')));
        $remarks = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['remarks'] ?? '')));
        $receiver = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['received_by'] ?? '')));

        if (mb_strlen($location) > 150) {
            $errors['location'] = 'The place can be at most 150 characters.';
        }

        if (mb_strlen($remarks) > 300) {
            $errors['remarks'] = 'A note can be at most 300 characters.';
        } elseif (in_array($status, ['failed_attempt', 'returned', 'lost'], true) && mb_strlen($remarks) < 3) {
            $errors['remarks'] = 'Say what happened (the customer was away, the address was wrong, it was damaged…).';
        }

        $receiverNeeded = $status === 'delivered' && ($source === 'app' || in_array($carrier?->kind, ['own_fleet', 'customer_pickup'], true));

        if (mb_strlen($receiver) > 150) {
            $errors['received_by'] = 'The name can be at most 150 characters.';
        } elseif ($receiverNeeded && mb_strlen($receiver) < 2) {
            $errors['received_by'] = 'Say who received the goods.';
        }

        // the phone's position (both or neither)
        [$lat, $lng, $accuracy] = [trim((string) ($input['latitude'] ?? '')), trim((string) ($input['longitude'] ?? '')), trim((string) ($input['accuracy_m'] ?? ''))];

        if (($lat === '') !== ($lng === '')) {
            $errors['latitude'] = 'Send both the latitude and the longitude, or neither.';
        } elseif ($lat !== '' && (! is_numeric($lat) || ! is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180)) {
            $errors['latitude'] = 'The position is not a valid latitude and longitude.';
        }

        if ($accuracy !== '' && (! ctype_digit($accuracy) || (int) $accuracy > 100000)) {
            $errors['accuracy_m'] = 'The accuracy is a whole number of metres.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'status' => $status, 'occurred_at' => $at, 'location' => $location === '' ? null : $location, 'remarks' => $remarks === '' ? null : $remarks,
            'received_by' => $status === 'delivered' && $receiver !== '' ? $receiver : null,
            'latitude' => $lat === '' ? null : number_format((float) $lat, 7, '.', ''), 'longitude' => $lng === '' ? null : number_format((float) $lng, 7, '.', ''),
            'accuracy_m' => $accuracy === '' ? null : (int) $accuracy,
        ];
    }

    /** @param  array<string, mixed>  $step */
    private function writeEvent(Shipment $shipment, array $step, User $actor): void
    {
        $event = new ShipmentEvent;
        $event->forceFill([
            'company_id' => (int) $shipment->company_id, 'shipment_id' => $shipment->getKey(), 'status' => $step['status'], 'occurred_at' => $step['occurred_at'],
            'location' => $step['location'] ?? null, 'remarks' => $step['remarks'] ?? null, 'received_by' => $step['received_by'] ?? null,
            'latitude' => $step['latitude'] ?? null, 'longitude' => $step['longitude'] ?? null, 'accuracy_m' => $step['accuracy_m'] ?? null,
            'source' => $step['source'], 'entry_key' => $step['entry_key'] ?? null, 'recorded_by' => $actor->getKey(),
        ])->save();
    }

    /**
     * Save a booking; two people entering the same tracking number at the same moment both pass the check, and the unique key stops the second.
     *
     * @throws ValidationException
     */
    private function save(Shipment $shipment): void
    {
        try {
            $shipment->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['tracking_number' => 'This tracking number has just been put on another shipment.']);
        }
    }

    /** A phone number as its digits ('' when blank, false when it is not one): an Indian mobile as ten digits, anything else 6 to 15 digits. */
    private function phone(string $value): string|false
    {
        $digits = (string) preg_replace('/\D/', '', $value);

        if ($digits === '') {
            return '';
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '91') && preg_match('/^[6-9]/', substr($digits, 2)) === 1) {
            $digits = substr($digits, 2);
        }

        return strlen($digits) >= 6 && strlen($digits) <= 15 ? $digits : false;
    }

    /** @throws FieldRuleException */
    private function lock(Shipment $shipment, User $actor): Shipment
    {
        $fresh = Shipment::query()->lockForUpdate()->findOrFail($shipment->getKey());
        $this->assertBranch((int) $fresh->location_id, (int) $fresh->company_id, $actor);

        return $fresh;
    }

    /** @throws FieldRuleException */
    private function assertBranch(int $locationId, int $companyId, User $actor): void
    {
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if ($reach !== null && ! in_array($locationId, $reach, true)) {
            throw new FieldRuleException('This is in a branch you do not work in.');
        }
    }
}
