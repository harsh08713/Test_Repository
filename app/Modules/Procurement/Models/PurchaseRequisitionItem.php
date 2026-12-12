<?php

namespace App\Modules\Procurement\Models;

use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Unit;
use App\Modules\Procurement\Policies\PurchaseRequisitionChildPolicy;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One line of a purchase requisition. Written only through PurchaseRequisitionService, and only while the requisition is a draft or was sent back.
 *
 * @property int $purchase_requisition_id
 * @property int $line_no
 * @property int $item_id
 * @property int $unit_id
 * @property string $item_name
 * @property string $quantity in the line's unit
 * @property string $base_quantity in the item's base unit
 * @property string|null $estimated_rate per line unit; null = no cost known
 * @property string|null $estimated_amount
 * @property string|null $notes
 */
#[UsePolicy(PurchaseRequisitionChildPolicy::class)]
class PurchaseRequisitionItem extends TenantModel
{
    use ValidatesParentCompany;

    protected $attributes = [];

    protected static function booted(): void
    {
        $guard = function (self $line) {
            $status = DB::table('purchase_requisitions')->where('id', $line->purchase_requisition_id)->value('approval_status');

            if (! in_array($status, ['draft', 'rejected'], true)) {
                throw new LogicException('The lines of a purchase requisition that is waiting for approval or approved cannot be changed.');
            }
        };

        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return ['line_no' => 'integer', 'quantity' => 'decimal:3', 'base_quantity' => 'decimal:3', 'estimated_rate' => 'decimal:4', 'estimated_amount' => 'decimal:2'];
    }

    /** @return BelongsTo<PurchaseRequisition, $this> */
    public function requisition(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequisition::class, 'purchase_requisition_id');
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

    /** @return HasMany<PurchaseOrderItem, $this> */
    public function orderLines(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class, 'purchase_requisition_item_id');
    }

    protected function companyScopedParents(): array
    {
        return ['purchase_requisition_id' => PurchaseRequisition::class, 'item_id' => Item::class, 'unit_id' => Unit::class];
    }

    protected function auditLogName(): string
    {
        return 'purchase_requisition_items';
    }
}
