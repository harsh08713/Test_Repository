<?php

namespace App\Modules\Commission\Models;

use App\Models\User;
use App\Modules\CRM\Models\SalesTeam;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One rate of a plan version: for a salesperson, a team and/or a product group (blank = any). Changes only while its version is a draft.
 *
 * @property int $id
 * @property int $company_id
 * @property int $commission_plan_version_id
 * @property int|null $user_id
 * @property int|null $sales_team_id
 * @property int|null $item_group_id
 * @property string $rate_percent
 */
class CommissionRule extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['rate_percent' => 'decimal:4'];
    }

    protected static function booted(): void
    {
        $guard = function (self $rule) {
            if (DB::table('commission_plan_versions')->where('id', $rule->commission_plan_version_id)->value('state') === 'published') {
                throw new LogicException('The rules of a published version never change: make a new version.');
            }
        };

        static::updating($guard);
        static::deleting($guard);
    }

    /** @return BelongsTo<User, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<SalesTeam, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(SalesTeam::class, 'sales_team_id');
    }

    /** @return BelongsTo<ItemGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(ItemGroup::class, 'item_group_id');
    }
}
