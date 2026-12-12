<?php

namespace App\Modules\Commission\Models;

use App\Models\User;
use App\Modules\Commission\Policies\CommissionRunPolicy;
use App\Modules\Shared\Contracts\ApprovableDocument;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Concerns\Approvable;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A calculation of a scheme for a period — an approval document (maker–checker: the person who calculated it does not approve it). Its figures and lines are written once, by
 * `CommissionRunService::calculate`, and never change; only its approval and, for a draft or a rejected one, being **superseded** by a recalculation move. An approved run is never
 * superseded: a recalculation of the same period is a new run that pays only the difference (`payable_amount`).
 *
 * @property string $run_number
 * @property int $commission_plan_id
 * @property int $commission_plan_version_id
 * @property Carbon $period_from
 * @property Carbon $period_to
 * @property int $run_version
 * @property string $state current|superseded
 * @property string $base_amount
 * @property string $commission_amount
 * @property string $already_approved
 * @property string $payable_amount
 * @property Carbon|null $approved_at
 * @property Carbon $calculated_at
 * @property int|null $calculated_by
 */
#[UsePolicy(CommissionRunPolicy::class)]
class CommissionRun extends TenantModel implements ApprovableDocument
{
    use Approvable;

    /** What may still be written once a run exists: its approval, and (draft or rejected only) being superseded. */
    private const MOVING_COLUMNS = ['approval_status', 'approved_by', 'approved_at', 'state', 'updated_by', 'updated_at'];

    protected $attributes = ['state' => 'current'];

    protected function casts(): array
    {
        return [
            'period_from' => 'date:Y-m-d', 'period_to' => 'date:Y-m-d', 'calculated_at' => 'datetime', 'run_version' => 'integer',
            'base_amount' => 'decimal:2', 'commission_amount' => 'decimal:2', 'already_approved' => 'decimal:2', 'payable_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $run) {
            if (array_diff(array_keys($run->getDirty()), self::MOVING_COLUMNS) !== []) {
                throw new LogicException('A commission run never changes: calculate the period again instead.');
            }

            if ($run->isDirty('state') && in_array((string) $run->getRawOriginal('approval_status'), ['pending', 'approved'], true)) {
                throw new LogicException('A run that is waiting for approval or approved is never superseded.');
            }
        });

        static::deleting(fn () => throw new LogicException('A commission run is never deleted.'));
    }

    public function approvalDocumentType(): DocumentType
    {
        return DocumentType::Commission;
    }

    public function approvalUrl(): ?string
    {
        return route('commission.runs.show', $this);
    }

    public function approvalAmount(): ?string
    {
        return bcadd((string) $this->payable_amount, '0', 2);
    }

    public function approvalTitle(): string
    {
        return 'Commission '.$this->run_number;
    }

    /** @throws ApprovalStateException */
    public function beforeSubmitForApproval(): void
    {
        if ($this->state !== 'current') {
            throw ApprovalStateException::notReady('This run has been replaced by a newer calculation.');
        }
    }

    public function isCurrent(): bool
    {
        return $this->state === 'current';
    }

    /** @return BelongsTo<CommissionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(CommissionPlan::class, 'commission_plan_id');
    }

    /** @return BelongsTo<CommissionPlanVersion, $this> */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(CommissionPlanVersion::class, 'commission_plan_version_id');
    }

    /** @return HasMany<CommissionRunLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(CommissionRunLine::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function calculator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculated_by');
    }
}
