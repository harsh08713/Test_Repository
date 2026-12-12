<?php

namespace App\Modules\Procurement\Models;

use App\Modules\Inventory\Models\Batch;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Unit;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One line of a purchase return: how much of a receipt line goes back, and whether it comes out of stock (`accepted`) or was rejected at the receipt and never
 * entered it (`rejected`). Written only by PurchaseReturnService, and only while the return is a draft or was sent back.
 *
 * @property int $purchase_return_id
 * @property int $grn_item_id
 * @property int $line_no
 * @property string $kind accepted|rejected
 * @property int $item_id
 * @property int $unit_id
 * @property string $item_name
 * @property string $quantity in the receipt's unit
 * @property string $base_quantity
 * @property string $unit_cost per base unit, the receipt line's own
 * @property string $amount
 * @property int|null $batch_id
 * @property string|null $batch_no
 */
class PurchaseReturnItem extends TenantModel
{
    use ValidatesParentCompany;

    public const KINDS = ['accepted' => 'From stock (accepted goods)', 'rejected' => 'Rejected at the receipt'];

    protected $attributes = [];

    protected static function booted(): void
    {
        $guard = function (self $line) {
            $status = DB::table('purchase_returns')->where('id', $line->purchase_return_id)->value('approval_status');

            if (! in_array($status, ['draft', 'rejected'], true)) {
                throw new LogicException('The lines of a purchase return that is waiting for approval or approved cannot be changed.');
            }
        };

        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return ['line_no' => 'integer', 'quantity' => 'decimal:3', 'base_quantity' => 'decimal:3', 'unit_cost' => 'decimal:4', 'amount' => 'decimal:2'];
    }

    /** @return BelongsTo<PurchaseReturn, $this> */
    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class);
    }

    /** @return BelongsTo<GrnItem, $this> */
    public function grnLine(): BelongsTo
    {
        return $this->belongsTo(GrnItem::class, 'grn_item_id');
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

    /** @return BelongsTo<Batch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function leavesStock(): bool
    {
        return $this->kind === 'accepted';
    }

    protected function companyScopedParents(): array
    {
        return ['purchase_return_id' => PurchaseReturn::class, 'grn_item_id' => GrnItem::class, 'item_id' => Item::class, 'unit_id' => Unit::class];
    }

    protected function auditLogName(): string
    {
        return 'purchase_return_items';
    }
}
