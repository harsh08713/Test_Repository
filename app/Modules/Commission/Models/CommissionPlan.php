<?php

namespace App\Modules\Commission\Models;

use App\Modules\Commission\Policies\CommissionPlanPolicy;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An incentive scheme (brief §6.11): a plain master — what it pays is in its versions (`CommissionPlanVersion`), changed only through `CommissionPlanService`.
 *
 * @property string $code
 * @property string $name
 */
#[Fillable(['code', 'name', 'status', 'remarks'])]
#[UsePolicy(CommissionPlanPolicy::class)]
class CommissionPlan extends TenantModel
{
    /** @return HasMany<CommissionPlanVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(CommissionPlanVersion::class)->orderByDesc('version');
    }
}
