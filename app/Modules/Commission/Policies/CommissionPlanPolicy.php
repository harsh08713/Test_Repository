<?php

namespace App\Modules\Commission\Policies;

use App\Models\User;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/** Schemes are seen by anyone who may see commission (a published scheme is meant to be known); made and changed with `commission.edit`. Never deleted. */
class CommissionPlanPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'commission';
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }
}
