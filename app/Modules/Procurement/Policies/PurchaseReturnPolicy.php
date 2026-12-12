<?php

namespace App\Modules\Procurement\Policies;

use App\Models\User;
use App\Modules\Procurement\Models\Grn;
use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Shared\Enums\PermissionAction;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * Purchase returns and debit notes: the matrix (`purchase_return.*`) and the branch (BaseDocumentPolicy's tenant check, like goods receipts). Pending and
 * approved returns are locked; none is deleted.
 */
class PurchaseReturnPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'purchase_return';
    }

    /** Return goods against this receipt: the permission, a receipt in one's branches, approved and in stock. */
    public function makeFor(User $user, Grn $grn): bool
    {
        return $this->allows($user, PermissionAction::Create) && $this->withinTenant($user, $grn) && $grn->isApproved() && $grn->posted_at !== null;
    }

    public function submit(User $user, Model $model): bool
    {
        return $this->update($user, $model);
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function viewAudit(User $user, PurchaseReturn $return): bool
    {
        return $user->can('purchase_return.view_audit') && $this->view($user, $return);
    }
}
