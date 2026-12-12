<?php

namespace App\Modules\Sales\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * The GST e-invoice or e-way bill of a sales invoice: the file handed to the government portal and what the portal answered. Written only by `GstFilingService`. The file never changes once
 * it is registered (the portal has it); a registered document changes only to be cancelled; a cancelled one never changes again. Never deleted.
 *
 * @property int $id
 * @property int $company_id
 * @property int $location_id
 * @property int $sales_invoice_id
 * @property string $kind einvoice|ewaybill
 * @property string $state prepared|registered|cancelled
 * @property string $payload
 * @property string $payload_hash
 * @property int|null $prepared_by
 * @property Carbon $prepared_at
 * @property string|null $irn
 * @property string|null $ack_no
 * @property Carbon|null $ack_date
 * @property string|null $signed_qr
 * @property string|null $ewb_no
 * @property Carbon|null $ewb_date
 * @property Carbon|null $valid_until
 * @property int|null $registered_by
 * @property Carbon|null $registered_at
 * @property string|null $cancel_reason
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 */
class GstDocument extends Model
{
    use BelongsToCompany, BelongsToLocation;

    public const KINDS = ['einvoice' => 'E-invoice', 'ewaybill' => 'E-way bill'];

    public const STATES = ['prepared' => 'File made, not yet registered', 'registered' => 'Registered on the portal', 'cancelled' => 'Cancelled'];

    protected $guarded = ['id', 'company_id', 'live_key'];

    protected function casts(): array
    {
        return [
            'prepared_at' => 'datetime', 'ack_date' => 'datetime', 'ewb_date' => 'datetime', 'valid_until' => 'datetime', 'registered_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $doc) {
            $was = (string) $doc->getRawOriginal('state');

            if ($was === 'cancelled') {
                throw new LogicException('A cancelled GST document does not change.');
            }

            // a registered one may be cancelled, or be given the portal's signed QR code once when it was recorded without it — nothing else
            $qrOnly = $doc->getRawOriginal('signed_qr') === null && array_diff(array_keys($doc->getDirty()), ['signed_qr', 'updated_at']) === [];

            if ($was === 'registered' && ! $qrOnly && ($doc->isDirty(['payload', 'irn', 'ack_no', 'ack_date', 'signed_qr', 'ewb_no', 'ewb_date', 'valid_until']) || $doc->state !== 'cancelled')) {
                throw new LogicException('A registered GST document can only be cancelled: the portal already has it.');
            }
        });

        static::deleting(fn () => throw new LogicException('A GST document is never deleted: cancel it instead.'));
    }

    /** @return BelongsTo<SalesInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    /** @return BelongsTo<User, $this> */
    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    /** @return BelongsTo<User, $this> */
    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }
}
