<?php

namespace App\Modules\Procurement\Models;

use App\Models\User;
use App\Modules\Masters\Models\Department;
use App\Modules\Procurement\Policies\PurchaseRequisitionPolicy;
use App\Modules\Procurement\Services\PurchaseRequisitionService;
use App\Modules\Procurement\Services\RequisitionFigures;
use App\Modules\Shared\Contracts\ApprovableDocument;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Concerns\Approvable;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A request ("indent") from a department for items to be bought for one branch by a date. An approval document: pending and approved requisitions never
 * change (only closing or cancelling moves one). Once approved and open, Purchase orders its lines on purchase orders; what has been ordered is worked out
 * from the order lines that name a requisition line (RequisitionFigures), never stored here.
 *
 * @property string $requisition_number
 * @property Carbon $requisition_date
 * @property Carbon $needed_by
 * @property int $location_id
 * @property int|null $department_id
 * @property string $purpose
 * @property string $priority normal|urgent
 * @property string $source manual|reorder|plan
 * @property string $state open|closed|cancelled
 * @property string $estimated_value
 * @property int $lines_without_cost
 * @property Carbon|null $closed_at
 * @property string|null $close_reason
 * @property int|null $closed_by
 */
#[UsePolicy(PurchaseRequisitionPolicy::class)]
class PurchaseRequisition extends TenantModel implements ApprovableDocument
{
    use Approvable, BelongsToLocation, ValidatesParentCompany;

    public const PRIORITIES = ['normal' => 'Normal', 'urgent' => 'Urgent'];

    public const SOURCES = ['manual' => 'Typed in', 'reorder' => 'Reorder suggestions', 'plan' => 'Material plan'];

    private const MOVING_COLUMNS = ['approval_status', 'approved_by', 'approved_at', 'state', 'closed_at', 'close_reason', 'closed_by', 'updated_by', 'updated_at'];

    /** A requisition has no active/inactive `status`: its state says where it stands. */
    protected $attributes = ['state' => 'open', 'priority' => 'normal', 'source' => 'manual', 'estimated_value' => '0.00', 'lines_without_cost' => 0];

    protected static function booted(): void
    {
        static::updating(function (self $requisition) {
            $approval = (string) $requisition->getRawOriginal('approval_status');

            if (in_array($approval, ['pending', 'approved'], true) && array_diff(array_keys($requisition->getDirty()), self::MOVING_COLUMNS) !== []) {
                throw new LogicException('A purchase requisition that is waiting for approval or approved cannot be changed.');
            }

            if (in_array((string) $requisition->getRawOriginal('state'), ['closed', 'cancelled'], true) && $requisition->isDirty('state')) {
                throw new LogicException('A closed or cancelled purchase requisition does not move again.');
            }
        });

        static::deleting(fn () => throw new LogicException('A purchase requisition is never deleted: cancel it instead.'));
    }

    protected function casts(): array
    {
        return [
            'requisition_date' => 'date:Y-m-d', 'needed_by' => 'date:Y-m-d', 'estimated_value' => 'decimal:2', 'lines_without_cost' => 'integer', 'closed_at' => 'datetime',
        ];
    }

    public function approvalDocumentType(): DocumentType
    {
        return DocumentType::PurchaseRequisition;
    }

    public function approvalUrl(): ?string
    {
        return route('procurement.requisitions.show', $this);
    }

    /** What approval levels by amount read: the estimate of the lines whose cost is known (a line with no cost adds nothing). */
    public function approvalAmount(): ?string
    {
        return bcadd((string) $this->estimated_value, '0', 2);
    }

    public function approvalTitle(): string
    {
        return "Purchase requisition {$this->requisition_number} — needed by {$this->needed_by->format('d-m-Y')}";
    }

    /** Anyone holding `purchase_requisition.approve` (other than the maker) decides. */
    public function defaultApproverRole(): ?string
    {
        return null;
    }

    /** @throws ApprovalStateException */
    public function beforeSubmitForApproval(): void
    {
        if ($this->state !== 'open') {
            throw ApprovalStateException::notReady('A closed or cancelled requisition cannot be sent for approval.');
        }

        if ($this->items()->doesntExist()) {
            throw ApprovalStateException::notReady('Add at least one item before sending the requisition for approval.');
        }

        if (($problem = app(PurchaseRequisitionService::class)->problemBeforeSubmit($this)) !== null) {
            throw ApprovalStateException::notReady($problem);
        }
    }

    /**
     * What the approver decides on: the branch, the dates, the purpose and every line — a change after submission is refused at approval.
     *
     * @return array<string, mixed>
     */
    protected function approvalFingerprintParts(): array
    {
        return [
            'requisition' => Arr::only($this->getAttributes(), ['company_id', 'location_id', 'requisition_date', 'needed_by', 'department_id', 'purpose', 'priority', 'estimated_value']),
            'lines' => $this->items()->get()->map(fn (PurchaseRequisitionItem $l) => Arr::only($l->getAttributes(), ['line_no', 'item_id', 'unit_id', 'quantity', 'base_quantity', 'estimated_rate', 'estimated_amount']))->all(),
        ];
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<PurchaseRequisitionItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseRequisitionItem::class)->orderBy('line_no');
    }

    public function isOpen(): bool
    {
        return $this->state === 'open';
    }

    /** May Purchase order its lines: approved and still open? */
    public function isOrderable(): bool
    {
        return $this->isApproved() && $this->isOpen();
    }

    /**
     * Approved, open requisitions that still have something to order — the buyer's queue. The list's "To order" filter and the Today tile both use this, so
     * the tile's number is the list's row count.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeToOrder(Builder $query): Builder
    {
        return $query->where('purchase_requisitions.approval_status', 'approved')->where('purchase_requisitions.state', 'open')
            ->whereExists(fn ($q) => $q->from('purchase_requisition_items as ri')->whereColumn('ri.purchase_requisition_id', 'purchase_requisitions.id')
                ->whereNull('ri.deleted_at')->whereRaw('ri.base_quantity > '.RequisitionFigures::ORDERED_SQL));
    }

    protected function companyScopedParents(): array
    {
        return ['department_id' => Department::class];
    }
}
