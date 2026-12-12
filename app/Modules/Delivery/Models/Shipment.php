<?php

namespace App\Modules\Delivery\Models;

use App\Models\User;
use App\Modules\Delivery\Policies\ShipmentPolicy;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One consignment of an issued invoice on its way to the customer. **Booked** (the details can still be corrected) → **dispatched** → **in transit** → **out for
 * delivery** (→ **delivery attempt failed** → out for delivery again) → **delivered**, **returned** to us or **lost**; or **cancelled** before it left. Where it stands
 * is written only by ShipmentService from its events (`shipment_events`, append-only): it never moves back, and a finished one never changes. Never deleted.
 *
 * @property string $shipment_number
 * @property int $location_id
 * @property int $sales_invoice_id
 * @property int $customer_ledger_id
 * @property string $customer_name
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string $address_line1
 * @property string|null $address_line2
 * @property string $city
 * @property string $pin_code
 * @property string|null $state_name
 * @property int $carrier_id
 * @property string|null $tracking_number
 * @property string|null $vehicle_number
 * @property int|null $driver_user_id
 * @property string|null $driver_name
 * @property string|null $driver_phone
 * @property int $packages
 * @property string|null $weight_kg
 * @property string $declared_value
 * @property string|null $freight_amount
 * @property Carbon $promised_by
 * @property string $status
 * @property Carbon $status_at
 * @property Carbon|null $dispatched_at
 * @property Carbon|null $delivered_at
 * @property string|null $received_by
 * @property string|null $delivery_latitude
 * @property string|null $delivery_longitude
 * @property int|null $delivery_accuracy_m
 * @property string|null $cancel_reason
 */
#[UsePolicy(ShipmentPolicy::class)]
class Shipment extends TenantModel
{
    use BelongsToLocation, ValidatesParentCompany;

    public const STATUSES = [
        'booked' => 'Booked', 'dispatched' => 'Dispatched', 'in_transit' => 'In transit', 'out_for_delivery' => 'Out for delivery',
        'failed_attempt' => 'Delivery attempt failed', 'delivered' => 'Delivered', 'returned' => 'Returned to us', 'lost' => 'Lost or damaged', 'cancelled' => 'Cancelled',
    ];

    /** How far along a status is: a shipment never moves to a lower rank (a failed attempt and out for delivery are the same step, and can follow each other). */
    public const RANK = ['booked' => 0, 'dispatched' => 1, 'in_transit' => 2, 'out_for_delivery' => 3, 'failed_attempt' => 3, 'delivered' => 9, 'returned' => 9, 'lost' => 9, 'cancelled' => 9];

    /** A shipment in one of these is finished: nothing more is recorded on it. */
    public const FINISHED = ['delivered', 'returned', 'lost', 'cancelled'];

    /** Still on its way (or waiting to leave): what can be late. */
    public const ON_THE_WAY = ['booked', 'dispatched', 'in_transit', 'out_for_delivery', 'failed_attempt'];

    /** What may still change once it has left: only where it stands. */
    private const MOVING_COLUMNS = ['status', 'status_at', 'dispatched_at', 'delivered_at', 'received_by', 'delivery_latitude', 'delivery_longitude', 'delivery_accuracy_m', 'cancel_reason', 'updated_by', 'updated_at'];

    /** No active/inactive `status` column of the master kind: the status here is where the shipment stands. */
    protected $attributes = ['status' => 'booked', 'packages' => 1, 'declared_value' => '0.00'];

    protected static function booted(): void
    {
        static::updating(function (self $shipment) {
            $was = (string) $shipment->getRawOriginal('status');

            if (in_array($was, self::FINISHED, true)) {
                throw new LogicException('A shipment that is delivered, returned, lost or cancelled does not change.');
            }

            if ($was !== 'booked' && array_diff(array_keys($shipment->getDirty()), self::MOVING_COLUMNS) !== []) {
                throw new LogicException('A shipment that has left keeps its details: only its progress is recorded.');
            }
        });

        static::deleting(fn () => throw new LogicException('A shipment is never deleted: cancel it before it leaves.'));
    }

    protected function casts(): array
    {
        return [
            'packages' => 'integer', 'weight_kg' => 'decimal:3', 'declared_value' => 'decimal:2', 'freight_amount' => 'decimal:2', 'promised_by' => 'date:Y-m-d',
            'status_at' => 'datetime', 'dispatched_at' => 'datetime', 'delivered_at' => 'datetime', 'delivery_latitude' => 'decimal:7', 'delivery_longitude' => 'decimal:7',
            'delivery_accuracy_m' => 'integer',
        ];
    }

    /** @return BelongsTo<SalesInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    /** @return BelongsTo<Ledger, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'customer_ledger_id');
    }

    /** @return BelongsTo<Carrier, $this> */
    public function carrier(): BelongsTo
    {
        return $this->belongsTo(Carrier::class);
    }

    /** @return BelongsTo<User, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<ShipmentEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    public function isBooked(): bool
    {
        return $this->status === 'booked';
    }

    public function isFinished(): bool
    {
        return in_array($this->status, self::FINISHED, true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** Still on its way and past the date delivery was promised by. */
    public function isLate(?CarbonInterface $today = null): bool
    {
        return in_array($this->status, self::ON_THE_WAY, true) && $this->promised_by->toDateString() < ($today ?? now())->toDateString();
    }

    /**
     * Shipments still on their way (or not yet left) whose promised delivery date has passed. The list's "Late" filter and the Today tile both use this.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeLate(Builder $query, CarbonInterface $today): Builder
    {
        return $query->whereIn('shipments.status', self::ON_THE_WAY)->where('shipments.promised_by', '<', $today->toDateString());
    }

    /**
     * "Ship to" as lines for a label or a page.
     *
     * @return list<string>
     */
    public function addressLines(): array
    {
        return array_values(array_filter([$this->address_line1, $this->address_line2, trim($this->city.' '.$this->pin_code), $this->state_name], fn ($l) => $l !== null && trim((string) $l) !== ''));
    }

    protected function companyScopedParents(): array
    {
        return ['sales_invoice_id' => SalesInvoice::class, 'customer_ledger_id' => Ledger::class, 'carrier_id' => Carrier::class];
    }
}
