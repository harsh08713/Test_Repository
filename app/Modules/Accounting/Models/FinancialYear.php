<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Shared\Models\Concerns\Auditable;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A financial year the books are open for. Opened by FinancialYears (the first one where the books begin, then each next one in turn); never changed or
 * removed — the dates of every voucher of the year hang on it. Closing a year (carrying profit to capital) is A4.
 *
 * @property int $id
 * @property int $company_id
 * @property string $label
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property int|null $created_by
 */
#[Fillable([])]
class FinancialYear extends Model
{
    use Auditable, BelongsToCompany;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A financial year is never changed: the vouchers of the year hang on its dates.'));
        static::deleting(fn () => throw new LogicException('A financial year is never removed.'));
    }

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function contains(string $date): bool
    {
        return $date >= $this->starts_on->toDateString() && $date <= $this->ends_on->toDateString();
    }

    protected function auditLogName(): string
    {
        return 'financial_years';
    }
}
