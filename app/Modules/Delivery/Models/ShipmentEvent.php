<?php

namespace App\Modules\Delivery\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One step of a shipment's journey: what happened, when, where, and — on delivery — who received it and where the phone was. Append-only evidence written by
 * ShipmentService (once per entry key), never edited or deleted: a wrong step is followed by a right one, with a note.
 *
 * @property int $shipment_id
 * @property string $status
 * @property Carbon $occurred_at
 * @property string|null $location
 * @property string|null $remarks
 * @property string|null $received_by
 * @property string|null $latitude
 * @property string|null $longitude
 * @property int|null $accuracy_m
 * @property string $source screen|app
 * @property string|null $entry_key
 * @property int|null $recorded_by
 */
class ShipmentEvent extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'latitude' => 'decimal:7', 'longitude' => 'decimal:7', 'accuracy_m' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A step of a shipment is a record and cannot be changed.'));
        static::deleting(fn () => throw new LogicException('A step of a shipment is a record and cannot be deleted.'));
    }

    /** @return BelongsTo<Shipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** A map address for the phone's position (opened in the person's own map app; nothing is sent anywhere by the system). */
    public function mapLink(): ?string
    {
        return $this->latitude === null || $this->longitude === null ? null : 'https://www.google.com/maps?q='.rtrim(rtrim((string) $this->latitude, '0'), '.').','.rtrim(rtrim((string) $this->longitude, '0'), '.');
    }
}
