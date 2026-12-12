<?php

namespace App\Modules\Accounting\Models;

use App\Models\User;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Money set against a bill (A2): part of a posted voucher line (a receipt, a payment, a journal) or of an approved sales return (credit note).
 * **Append-only**: a settlement is undone by another row with the negative amount that points at it (`undoes_id`, at most once) — never changed, never removed.
 * Written only by `BillBook`.
 *
 * Kinds: `named` (the voucher named the bill), `oldest` (the voucher left it to the oldest bills first), `settled` (set against a bill later, by a person),
 * `credit_note` (an approved return against its invoice's bill), `undone` (takes an earlier row back: the money is on account again).
 *
 * @property int $id
 * @property int $company_id
 * @property int $bill_id
 * @property int|null $voucher_line_id
 * @property int|null $sales_return_id
 * @property string $amount
 * @property Carbon $allocated_on
 * @property string $kind
 * @property int|null $undoes_id
 * @property string $entry_key
 * @property string|null $reason
 * @property int|null $created_by
 * @property Carbon|null $created_at
 */
#[Fillable([])]
class BillAllocation extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A settlement is never changed: undo it, which records the money back on account.'));
        static::deleting(fn () => throw new LogicException('A settlement is never removed: undo it.'));
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'allocated_on' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }

    public function kindLabel(): string
    {
        return self::labelFor((string) $this->kind);
    }

    public static function labelFor(string $kind): string
    {
        return match ($kind) {
            'named' => 'Named on the voucher',
            'oldest' => 'Oldest bills first',
            'settled' => 'Set against later',
            'credit_note' => 'Credit note',
            'undone' => 'Undone',
            default => ucfirst($kind),
        };
    }

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /** @return BelongsTo<VoucherLine, $this> */
    public function voucherLine(): BelongsTo
    {
        return $this->belongsTo(VoucherLine::class);
    }

    /** @return BelongsTo<SalesReturn, $this> */
    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class);
    }

    /** @return BelongsTo<self, $this> */
    public function undoes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'undoes_id');
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
