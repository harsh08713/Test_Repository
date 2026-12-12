<?php

namespace App\Modules\Commission\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A version of a scheme: its rules, the dates it covers and how returns count. A **draft** can be changed; a **published** one never is — a change is a new version — so every run can be traced
 * to the rules it used. Written only by `CommissionPlanService`.
 *
 * @property int $id
 * @property int $company_id
 * @property int $commission_plan_id
 * @property int $version
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property string $state draft|published
 * @property string $returns deduct|ignore
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $published_by
 * @property Carbon|null $published_at
 */
class CommissionPlanVersion extends Model
{
    use BelongsToCompany;

    public const RETURNS = ['deduct' => 'Returns and credit notes in the period are taken back', 'ignore' => 'Returns do not change the commission'];

    protected $guarded = ['id', 'company_id'];

    protected $attributes = ['state' => 'draft', 'returns' => 'deduct'];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'effective_to' => 'date', 'published_at' => 'datetime', 'version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $version) {
            if ($version->getRawOriginal('state') === 'published') {
                throw new LogicException('A published commission plan version never changes: make a new version.');
            }
        });

        static::deleting(fn () => throw new LogicException('A commission plan version is never deleted.'));
    }

    public function isDraft(): bool
    {
        return $this->state === 'draft';
    }

    /** @return BelongsTo<CommissionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(CommissionPlan::class, 'commission_plan_id');
    }

    /** @return HasMany<CommissionRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(CommissionRule::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function label(): string
    {
        return 'v'.$this->version.' · from '.$this->effective_from->format('d-m-Y').($this->effective_to ? ' to '.$this->effective_to->format('d-m-Y') : '');
    }
}
