<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Finance\Models\CostCenter;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One line of a voucher: an account debited **or** credited (the database refuses both or neither), with an optional cost centre. The cash / bank head of a
 * payment, receipt or contra is a line too (line 1), so the lines are always the whole double entry. Written only by VoucherService, and only while the
 * voucher is a draft or was sent back.
 *
 * @property int $voucher_id
 * @property int $line_no
 * @property int $ledger_id
 * @property int|null $cost_center_id
 * @property string $debit
 * @property string $credit
 * @property string|null $narration
 * @property string|null $bill_mode new (a charge that enters a bill) | named | oldest | on_account (a payment); null = not bill by bill / the default
 * @property string|null $bill_reference
 * @property Carbon|null $bill_date
 * @property Carbon|null $bill_due_date
 */
class VoucherLine extends TenantModel
{
    use ValidatesParentCompany;

    protected $attributes = ['debit' => '0.00', 'credit' => '0.00'];

    protected static function booted(): void
    {
        $guard = function (self $line) {
            $voucher = DB::table('vouchers')->where('id', $line->voucher_id)->first(['approval_status', 'cancelled_at']);

            if ($voucher === null || ! in_array($voucher->approval_status, ['draft', 'rejected'], true) || $voucher->cancelled_at !== null) {
                throw new LogicException('The lines of a voucher that is waiting for approval, approved or cancelled cannot be changed.');
            }
        };

        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return ['line_no' => 'integer', 'debit' => 'decimal:2', 'credit' => 'decimal:2', 'bill_date' => 'date:Y-m-d', 'bill_due_date' => 'date:Y-m-d'];
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    /** @return HasMany<VoucherLineBill, $this> */
    public function namedBills(): HasMany
    {
        return $this->hasMany(VoucherLineBill::class)->orderBy('id');
    }

    /** @return BelongsTo<CostCenter, $this> */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class);
    }

    protected function companyScopedParents(): array
    {
        return ['voucher_id' => Voucher::class, 'ledger_id' => Ledger::class, 'cost_center_id' => CostCenter::class];
    }

    protected function auditLogName(): string
    {
        return 'voucher_lines';
    }
}
