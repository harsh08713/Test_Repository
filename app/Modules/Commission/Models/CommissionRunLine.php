<?php

namespace App\Modules\Commission\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One invoice line (or a returned line, negative) of a run, credited to a salesperson, with the rule and rate that paid it. Append-only.
 *
 * @property int $id
 * @property int $company_id
 * @property int $commission_run_id
 * @property int $user_id
 * @property string $source invoice|return
 * @property int $source_line_id
 * @property string $document_number
 * @property Carbon $document_date
 * @property string $item_name
 * @property int|null $item_group_id
 * @property string $base
 * @property string $rate_percent
 * @property int|null $commission_rule_id
 * @property string $commission
 */
class CommissionRunLine extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['document_date' => 'date', 'base' => 'decimal:2', 'rate_percent' => 'decimal:4', 'commission' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A line of a commission run never changes.'));
        static::deleting(fn () => throw new LogicException('A line of a commission run is never deleted.'));
    }

    /** @return BelongsTo<User, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
