<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One line of **the books**: an account debited or credited by a posted voucher, on the voucher's date, at its branch. Written only by VoucherPoster, once
 * per voucher line (`unique(voucher_line_id)`); **append-only evidence** — never changed or removed: a mistake is put right by a reversing voucher.
 * Every figure of the books (ledger statement, day book, trial balance) is read from these rows only, through BookFigures.
 *
 * @property int $id
 * @property int $company_id
 * @property int $location_id
 * @property int $financial_year_id
 * @property int $voucher_id
 * @property int $voucher_line_id
 * @property string $voucher_type
 * @property string $voucher_number
 * @property Carbon $entry_date
 * @property bool $is_opening
 * @property int $ledger_id
 * @property int|null $cost_center_id
 * @property string $debit
 * @property string $credit
 * @property string|null $narration
 * @property int|null $created_by
 * @property Carbon|null $created_at
 */
#[Fillable([])]
class LedgerEntry extends Model
{
    use BelongsToCompany, BelongsToLocation;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('An entry in the books is evidence: it is never changed. Reverse the voucher instead.'));
        static::deleting(fn () => throw new LogicException('An entry in the books is evidence: it is never removed.'));
    }

    protected function casts(): array
    {
        return ['entry_date' => 'date:Y-m-d', 'is_opening' => 'boolean', 'debit' => 'decimal:2', 'credit' => 'decimal:2', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }
}
