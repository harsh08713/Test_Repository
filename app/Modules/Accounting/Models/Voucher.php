<?php

namespace App\Modules\Accounting\Models;

use App\Models\User;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Policies\VoucherPolicy;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\Masters\Models\Ledger;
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
 * A voucher: payment, receipt, contra, journal or opening balances — an approval document of its branch, numbered in its type's series. It reaches the
 * books only when it is **approved and posted** (VoucherPoster writes one ledger entry per line, once). Its lines always balance (VoucherService).
 *
 * A pending or approved voucher never changes (the model refuses); a draft may be given up (*cancelled*, kept with its number); a posted voucher is put
 * right only by a **reversal** — another voucher with the sides swapped, approved like any other. Nothing is deleted.
 *
 * A3a: an **automatic** voucher (sales, credit note) is made by SalesPosting from an issued invoice / approved return, already approved, and names its
 * source (`source_type` + `source_id` + `source_event`, unique). Nobody changes or reverses it by hand: when its invoice is cancelled the system reverses it
 * (or, while it is not posted yet, withdraws it — the one change an automatic voucher accepts after approval).
 *
 * @property VoucherType $voucher_type
 * @property string $origin
 * @property string|null $source_type
 * @property int|null $source_id
 * @property string|null $source_event
 * @property string $voucher_number
 * @property Carbon $voucher_date
 * @property int $location_id
 * @property int $financial_year_id
 * @property int|null $head_ledger_id
 * @property string|null $reference_no
 * @property Carbon|null $reference_date
 * @property string|null $narration
 * @property string $total_amount
 * @property int|null $reverses_voucher_id
 * @property Carbon|null $reversed_at
 * @property int|null $reversed_by_voucher_id
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property int|null $approved_by
 * @property string|null $cancel_reason
 * @property Carbon|null $posted_at
 * @property Carbon|null $post_attempted_at
 * @property string|null $post_error
 */
#[UsePolicy(VoucherPolicy::class)]
class Voucher extends TenantModel implements ApprovableDocument
{
    use Approvable, BelongsToLocation, ValidatesParentCompany;

    /** What may still change on a voucher that waits for approval or is approved: the workflow's columns and the posting's. */
    private const MOVING_COLUMNS = ['approval_status', 'approved_by', 'approved_at', 'posted_at', 'post_attempted_at', 'post_error', 'reversed_at', 'reversed_by_voucher_id', 'updated_by', 'updated_at'];

    /** An automatic voucher that is not in the books yet may also be withdrawn (its invoice was cancelled first). */
    private const WITHDRAWING_COLUMNS = ['cancelled_at', 'cancelled_by', 'cancel_reason'];

    public const MANUAL = 'manual';

    public const AUTOMATIC = 'automatic';

    protected $attributes = ['total_amount' => '0.00', 'origin' => self::MANUAL];

    protected static function booted(): void
    {
        static::updating(function (self $voucher) {
            $approval = (string) $voucher->getRawOriginal('approval_status');

            $may = $voucher->getRawOriginal('origin') === self::AUTOMATIC && $voucher->getRawOriginal('posted_at') === null && $voucher->getRawOriginal('cancelled_at') === null
                ? [...self::MOVING_COLUMNS, ...self::WITHDRAWING_COLUMNS] : self::MOVING_COLUMNS;

            if (in_array($approval, ['pending', 'approved'], true) && array_diff(array_keys($voucher->getDirty()), $may) !== []) {
                throw new LogicException('A voucher that is waiting for approval or approved cannot be changed: reverse it instead.');
            }

            if ($voucher->getRawOriginal('posted_at') !== null && $voucher->isDirty('posted_at')) {
                throw new LogicException('A voucher is posted once.');
            }
        });

        static::deleting(fn () => throw new LogicException('A voucher is never deleted: a draft is cancelled, a posted one reversed.'));
    }

    protected function casts(): array
    {
        return [
            'voucher_type' => VoucherType::class, 'voucher_date' => 'date:Y-m-d', 'reference_date' => 'date:Y-m-d', 'total_amount' => 'decimal:2',
            'reversed_at' => 'datetime', 'cancelled_at' => 'datetime', 'posted_at' => 'datetime', 'post_attempted_at' => 'datetime',
        ];
    }

    public function approvalDocumentType(): DocumentType
    {
        return $this->voucher_type->documentType();
    }

    public function approvalUrl(): ?string
    {
        return route('accounts.vouchers.show', $this);
    }

    public function approvalTitle(): string
    {
        return "{$this->voucher_type->label()} voucher {$this->voucher_number}";
    }

    public function approvalAmount(): ?string
    {
        return bcadd((string) $this->total_amount, '0', 2);
    }

    /** Anyone holding the type's `approve` right (never the person who submitted it — maker–checker). */
    public function defaultApproverRole(): ?string
    {
        return null;
    }

    /** @throws ApprovalStateException */
    public function beforeSubmitForApproval(): void
    {
        if (($problem = app(VoucherService::class)->problemBeforeSubmit($this)) !== null) {
            throw ApprovalStateException::notReady($problem);
        }
    }

    public function isEditableByWorkflow(): bool
    {
        return $this->cancelled_at === null && $this->approval_status->isEditable();
    }

    public function isPosted(): bool
    {
        return $this->posted_at !== null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function isReversal(): bool
    {
        return $this->reverses_voucher_id !== null;
    }

    /** Made by the system from an approved document (A3a), not entered by a person. */
    public function isAutomatic(): bool
    {
        return $this->origin === self::AUTOMATIC;
    }

    /** Where it stands, in one word for the lists: cancelled, posted, reversed, approved (not posted yet), waiting, rejected, draft. */
    public function stateLabel(): string
    {
        return match (true) {
            $this->isCancelled() => 'Cancelled',
            $this->reversed_at !== null => 'Reversed',
            $this->isPosted() => 'Posted',
            default => $this->approval_status->label(),
        };
    }

    /** @return HasMany<VoucherLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(VoucherLine::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Ledger, $this> */
    public function headLedger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'head_ledger_id');
    }

    /** @return BelongsTo<FinancialYear, $this> */
    public function financialYear(): BelongsTo
    {
        return $this->belongsTo(FinancialYear::class);
    }

    /** @return BelongsTo<self, $this> */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_voucher_id');
    }

    /** @return BelongsTo<self, $this> */
    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_by_voucher_id');
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function companyScopedParents(): array
    {
        return ['head_ledger_id' => Ledger::class, 'reverses_voucher_id' => self::class, 'financial_year_id' => FinancialYear::class];
    }

    /**
     * What an approver signs off on: the voucher's date, branch, accounts and amounts — every line, with what each says about bills (A2).
     *
     * @return array<string, mixed>
     */
    protected function approvalFingerprintParts(): array
    {
        return [
            'voucher' => Arr::only($this->getAttributes(), ['company_id', 'location_id', 'voucher_type', 'voucher_date', 'head_ledger_id', 'reference_no', 'reference_date', 'narration', 'total_amount', 'reverses_voucher_id']),
            // a line's bill part is added only when it has one, so a voucher sent for approval before A2 keeps the fingerprint it was sent with
            'lines' => $this->lines()->with('namedBills')->get()->map(fn (VoucherLine $l) => Arr::only($l->getAttributes(), ['line_no', 'ledger_id', 'cost_center_id', 'debit', 'credit', 'narration'])
                + ($l->bill_mode === null && $l->namedBills->isEmpty() ? [] : [
                    'bill' => Arr::only($l->getAttributes(), ['bill_mode', 'bill_reference', 'bill_date', 'bill_due_date']),
                    'bills' => $l->namedBills->map(fn (VoucherLineBill $b) => [(int) $b->bill_id, (string) $b->amount])->all(),
                ]))->all(),
        ];
    }

    protected function auditLogName(): string
    {
        return 'vouchers';
    }
}
