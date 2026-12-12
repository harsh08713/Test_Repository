<?php

namespace App\Modules\Procurement\Models;

use App\Modules\Masters\Models\Ledger;
use App\Modules\Procurement\Policies\PurchaseReturnPolicy;
use App\Modules\Procurement\Services\PurchaseReturnService;
use App\Modules\Shared\Contracts\ApprovableDocument;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Concerns\Approvable;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A purchase return and the debit note that goes with it: goods sent back to the supplier against one approved goods receipt. Accepted goods leave stock
 * when it is approved (PurchaseReturnPoster, once); goods that were rejected at the receipt never entered stock and are only debited. Valued at the receipt's
 * own cost, before GST. An approval document: pending and approved ones never change, and none is deleted.
 *
 * @property string $return_number
 * @property Carbon $return_date
 * @property int $location_id
 * @property int $grn_id
 * @property int $purchase_order_id
 * @property int $supplier_ledger_id
 * @property string $supplier_name
 * @property string $reason
 * @property string|null $vehicle_no
 * @property string $total_value
 * @property string $stock_value
 * @property Carbon|null $posted_at
 * @property Carbon|null $post_attempted_at
 * @property string|null $post_error
 */
#[UsePolicy(PurchaseReturnPolicy::class)]
class PurchaseReturn extends TenantModel implements ApprovableDocument
{
    use Approvable, BelongsToLocation, ValidatesParentCompany;

    private const MOVING_COLUMNS = ['approval_status', 'approved_by', 'approved_at', 'posted_at', 'post_attempted_at', 'post_error', 'updated_by', 'updated_at'];

    /** A return has no active/inactive `status`: its approval says where it stands. */
    protected $attributes = ['total_value' => '0.00', 'stock_value' => '0.00'];

    protected static function booted(): void
    {
        static::updating(function (self $return) {
            $approval = (string) $return->getRawOriginal('approval_status');

            if (in_array($approval, ['pending', 'approved'], true) && array_diff(array_keys($return->getDirty()), self::MOVING_COLUMNS) !== []) {
                throw new LogicException('A purchase return that is waiting for approval or approved cannot be changed.');
            }
        });

        static::deleting(fn () => throw new LogicException('A purchase return is never deleted.'));
    }

    protected function casts(): array
    {
        return ['return_date' => 'date:Y-m-d', 'total_value' => 'decimal:2', 'stock_value' => 'decimal:2', 'posted_at' => 'datetime', 'post_attempted_at' => 'datetime'];
    }

    public function approvalDocumentType(): DocumentType
    {
        return DocumentType::PurchaseReturn;
    }

    public function approvalUrl(): ?string
    {
        return route('procurement.returns.show', $this);
    }

    public function approvalTitle(): string
    {
        return "Purchase return {$this->return_number} — {$this->supplier_name}";
    }

    public function approvalAmount(): ?string
    {
        return bcadd((string) $this->total_value, '0', 2);
    }

    /** Anyone holding `purchase_return.approve` (other than the maker) decides. */
    public function defaultApproverRole(): ?string
    {
        return null;
    }

    /**
     * Before it goes for approval the lines are checked again — against what the receipt still allows and, for goods out of stock, against what is on hand —
     * under a lock on the receipt, so two returns that each fit alone cannot both go through when together they do not.
     *
     * @throws ApprovalStateException
     */
    public function beforeSubmitForApproval(): void
    {
        if ($this->items()->doesntExist()) {
            throw ApprovalStateException::notReady('Add at least one line before sending this for approval.');
        }

        if (($problem = app(PurchaseReturnService::class)->problemBeforeSubmit($this)) !== null) {
            throw ApprovalStateException::notReady($problem);
        }
    }

    /** @return BelongsTo<Grn, $this> */
    public function grn(): BelongsTo
    {
        return $this->belongsTo(Grn::class);
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /** @return BelongsTo<Ledger, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'supplier_ledger_id');
    }

    /** @return HasMany<PurchaseReturnItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class)->orderBy('line_no');
    }

    public function isPosted(): bool
    {
        return $this->posted_at !== null;
    }

    protected function companyScopedParents(): array
    {
        return ['grn_id' => Grn::class, 'purchase_order_id' => PurchaseOrder::class, 'supplier_ledger_id' => Ledger::class];
    }

    /**
     * What an approver signs off on: the receipt, the reason and every line.
     *
     * @return array<string, mixed>
     */
    protected function approvalFingerprintParts(): array
    {
        return [
            'return' => Arr::only($this->getAttributes(), ['company_id', 'location_id', 'grn_id', 'supplier_ledger_id', 'return_date', 'reason', 'total_value']),
            'lines' => $this->items()->get()->map(fn (PurchaseReturnItem $l) => Arr::only($l->getAttributes(), ['grn_item_id', 'kind', 'quantity', 'base_quantity', 'unit_cost', 'amount', 'batch_id']))->all(),
        ];
    }

    protected function auditLogName(): string
    {
        return 'purchase_returns';
    }
}
