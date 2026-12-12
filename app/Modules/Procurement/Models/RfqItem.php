<?php

namespace App\Modules\Procurement\Models;

use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Unit;
use App\Modules\Procurement\Policies\RfqChildPolicy;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One line of a request for quotation. Written only through RfqService: changed freely while the request is a draft; once sent only the decision (supplier chosen,
 * its rate, the lowest valid rate, the reason) is written, once, when it is awarded.
 *
 * @property int $rfq_id
 * @property int $line_no
 * @property int $item_id
 * @property int $unit_id
 * @property string $item_name
 * @property string $quantity in the line's unit
 * @property string $base_quantity
 * @property int|null $purchase_requisition_item_id
 * @property string|null $notes
 * @property int|null $awarded_rfq_supplier_id
 * @property string|null $awarded_rate
 * @property string|null $lowest_rate
 * @property string|null $award_reason
 */
#[UsePolicy(RfqChildPolicy::class)]
class RfqItem extends TenantModel
{
    use ValidatesParentCompany;

    public const DECISION_COLUMNS = ['awarded_rfq_supplier_id', 'awarded_rate', 'lowest_rate', 'award_reason', 'updated_by', 'updated_at'];

    protected $attributes = [];

    protected static function booted(): void
    {
        $state = fn (self $line): string => (string) DB::table('rfqs')->where('id', $line->rfq_id)->value('state');

        static::creating(function (self $line) use ($state) {
            if ($state($line) !== 'draft') {
                throw new LogicException('Lines can be added to a request for quotation only while it is a draft.');
            }
        });

        static::updating(function (self $line) use ($state) {
            $now = $state($line);
            $decision = array_diff(array_keys($line->getDirty()), self::DECISION_COLUMNS) === [];

            if ($now !== 'draft' && ! ($now === 'sent' && $decision && $line->getRawOriginal('awarded_rfq_supplier_id') === null)) {
                throw new LogicException('The lines of a request for quotation that has been sent do not change; only the decision is written, once.');
            }
        });

        static::deleting(function (self $line) use ($state) {
            if ($state($line) !== 'draft') {
                throw new LogicException('Lines can be removed from a request for quotation only while it is a draft.');
            }
        });
    }

    protected function casts(): array
    {
        return ['line_no' => 'integer', 'quantity' => 'decimal:3', 'base_quantity' => 'decimal:3', 'awarded_rate' => 'decimal:4', 'lowest_rate' => 'decimal:4'];
    }

    /** @return BelongsTo<Rfq, $this> */
    public function rfq(): BelongsTo
    {
        return $this->belongsTo(Rfq::class);
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return BelongsTo<RfqSupplier, $this> */
    public function awardedSupplier(): BelongsTo
    {
        return $this->belongsTo(RfqSupplier::class, 'awarded_rfq_supplier_id');
    }

    /** @return HasMany<RfqQuoteLine, $this> */
    public function quotes(): HasMany
    {
        return $this->hasMany(RfqQuoteLine::class);
    }

    protected function companyScopedParents(): array
    {
        return ['rfq_id' => Rfq::class, 'item_id' => Item::class, 'unit_id' => Unit::class, 'purchase_requisition_item_id' => PurchaseRequisitionItem::class];
    }

    protected function auditLogName(): string
    {
        return 'rfq_items';
    }
}
