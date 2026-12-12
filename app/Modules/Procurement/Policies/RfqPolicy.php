<?php

namespace App\Modules\Procurement\Policies;

use App\Models\User;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Shared\Enums\PermissionAction;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * Requests for quotation, at the branches the person works in. `rfq.edit` changes a draft, sends it, asks more suppliers, records their quotations and cancels
 * it; **awarding** (choosing the supplier per line and making the purchase orders) is `rfq.award` together with `purchase_order.create`. Nothing is deleted.
 */
class RfqPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'rfq';
    }

    /** Change the lines, suppliers and terms: a draft only (once sent, the suppliers have the request as it was). */
    public function update(User $user, Model $model): bool
    {
        return $model instanceof Rfq && $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $model) && $model->isDraft();
    }

    public function send(User $user, Rfq $rfq): bool
    {
        return $this->update($user, $rfq);
    }

    /** Record a supplier's quotation (or that it declined), and ask another supplier: while the request is with the suppliers. */
    public function quote(User $user, Rfq $rfq): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $rfq) && $rfq->isSent();
    }

    /** Choose the supplier for each line and make the purchase orders. */
    public function award(User $user, Rfq $rfq): bool
    {
        return $user->can('rfq.award') && $user->can('purchase_order.create') && $this->view($user, $rfq) && $rfq->isSent();
    }

    public function cancel(User $user, Rfq $rfq): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $rfq) && $rfq->isOpen();
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function viewAudit(User $user, Rfq $rfq): bool
    {
        return $user->can('rfq.view_audit') && $this->view($user, $rfq);
    }
}
