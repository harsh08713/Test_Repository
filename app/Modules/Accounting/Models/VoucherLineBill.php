<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A bill a voucher line names, and how much of the line goes against it (A2) — part of the voucher (what the approver signs), so it changes only while the
 * voucher is a draft or was sent back, like the line itself. Waiting and approved-but-unposted vouchers **reserve** these amounts on the bill; posting turns them
 * into `bill_allocations`. Written only by VoucherService.
 *
 * @property int $id
 * @property int $company_id
 * @property int $voucher_line_id
 * @property int $bill_id
 * @property string $amount
 */
#[Fillable([])]
class VoucherLineBill extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected static function booted(): void
    {
        $guard = function (self $row) {
            $voucher = DB::table('voucher_lines')->join('vouchers', 'vouchers.id', '=', 'voucher_lines.voucher_id')
                ->where('voucher_lines.id', $row->voucher_line_id)->first(['vouchers.approval_status', 'vouchers.cancelled_at']);

            if ($voucher === null || ! in_array($voucher->approval_status, ['draft', 'rejected'], true) || $voucher->cancelled_at !== null) {
                throw new LogicException('The bills of a voucher that is waiting for approval, approved or cancelled cannot be changed.');
            }
        };

        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /** @return BelongsTo<VoucherLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(VoucherLine::class, 'voucher_line_id');
    }
}
