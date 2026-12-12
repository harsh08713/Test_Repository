<?php

namespace App\Modules\Procurement\Models;

use App\Modules\Masters\Models\Ledger;
use App\Modules\Procurement\Policies\RfqChildPolicy;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A supplier asked to quote on a request, and what it answered: **invited** → **quoted** (its quotation's reference, date, validity, terms and one price per line it
 * quoted for) or **declined**. Written only through RfqService; nothing changes once the request is ordered or cancelled. A supplier is removed only from a draft.
 *
 * @property int $rfq_id
 * @property int $supplier_ledger_id
 * @property string $supplier_name
 * @property string $state invited|quoted|declined
 * @property string|null $quote_reference
 * @property Carbon|null $quote_date
 * @property Carbon|null $valid_until
 * @property string|null $payment_terms
 * @property Carbon|null $recorded_at
 * @property int|null $recorded_by
 * @property string|null $decline_reason
 * @property int|null $purchase_order_id
 */
#[UsePolicy(RfqChildPolicy::class)]
class RfqSupplier extends TenantModel
{
    use ValidatesParentCompany;

    public const STATES = ['invited' => 'Waiting for a reply', 'quoted' => 'Quoted', 'declined' => 'Declined'];

    protected $attributes = ['state' => 'invited'];

    protected static function booted(): void
    {
        $state = fn (self $supplier): string => (string) DB::table('rfqs')->where('id', $supplier->rfq_id)->value('state');

        static::creating(function (self $supplier) use ($state) {
            if (! in_array($state($supplier), ['draft', 'sent'], true)) {
                throw new LogicException('A supplier can be asked only while the request for quotation is open.');
            }
        });

        static::updating(function (self $supplier) use ($state) {
            $now = $state($supplier);

            // the order is linked in the same transaction that awards the request, just before the request itself moves to "awarded"
            if (! in_array($now, ['draft', 'sent'], true)) {
                throw new LogicException('Nothing changes on a request for quotation that has been ordered or cancelled.');
            }

            if ($supplier->getRawOriginal('purchase_order_id') !== null) {
                throw new LogicException('The order made for this supplier is recorded once.');
            }
        });

        static::deleting(function (self $supplier) use ($state) {
            if ($state($supplier) !== 'draft') {
                throw new LogicException('A supplier can be taken off a request for quotation only while it is a draft.');
            }
        });
    }

    protected function casts(): array
    {
        return ['quote_date' => 'date:Y-m-d', 'valid_until' => 'date:Y-m-d', 'recorded_at' => 'datetime'];
    }

    /** @return BelongsTo<Rfq, $this> */
    public function rfq(): BelongsTo
    {
        return $this->belongsTo(Rfq::class);
    }

    /** @return BelongsTo<Ledger, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'supplier_ledger_id');
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /** @return HasMany<RfqQuoteLine, $this> */
    public function quoteLines(): HasMany
    {
        return $this->hasMany(RfqQuoteLine::class);
    }

    /** Has its quotation run past its valid-until date (as of the given day, today by default)? A quotation with no date stays valid. */
    public function hasExpired(?Carbon $on = null): bool
    {
        return $this->valid_until !== null && $this->valid_until->toDateString() < ($on ?? now())->toDateString();
    }

    protected function companyScopedParents(): array
    {
        return ['rfq_id' => Rfq::class, 'supplier_ledger_id' => Ledger::class, 'purchase_order_id' => PurchaseOrder::class];
    }

    protected function auditLogName(): string
    {
        return 'rfq_suppliers';
    }
}
