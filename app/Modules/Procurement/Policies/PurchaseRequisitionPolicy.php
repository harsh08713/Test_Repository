<?php

namespace App\Modules\Procurement\Policies;

use App\Models\User;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Shared\Enums\PermissionAction;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * Purchase requisitions: the matrix says who may raise, change and approve them, at the branches they work in; a pending or approved one is locked.
 * Closing and cancelling are `purchase_requisition.edit`. **Ordering** one is the buyer's right, `purchase_order.create`, on an approved, open requisition
 * the person may see. Nothing is deleted.
 */
class PurchaseRequisitionPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'purchase_requisition';
    }

    /** Withdraw it (nothing ordered) — not while it waits for a decision. */
    public function cancel(User $user, PurchaseRequisition $requisition): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $requisition) && $requisition->isOpen() && ! $requisition->isPendingApproval();
    }

    /** Say the rest of an approved requisition is no longer wanted. */
    public function close(User $user, PurchaseRequisition $requisition): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $requisition) && $requisition->isOrderable();
    }

    /** Put its lines on a purchase order. */
    public function order(User $user, PurchaseRequisition $requisition): bool
    {
        return $user->can('purchase_order.create') && $this->view($user, $requisition) && $requisition->isOrderable();
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function viewAudit(User $user, PurchaseRequisition $requisition): bool
    {
        return $user->can('purchase_requisition.view_audit') && $this->view($user, $requisition);
    }
}
