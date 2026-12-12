<?php

namespace App\Modules\JobWork\Policies;

use App\Models\User;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\Shared\Enums\PermissionAction;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * Job work orders: the matrix says who may make and change them (`job_work.*`). Sending material and recording what comes back move stock, so they are their own right, `job_work.move_stock`
 * (the stores and the shop floor). A draft can be changed; once material is out only entries move. Nothing is deleted.
 */
class JobWorkOrderPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'job_work';
    }

    public function update(User $user, Model $model): bool
    {
        return $model instanceof JobWorkOrder && $model->state === 'draft' && $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $model);
    }

    /** Send material, record a receipt, complete. */
    public function moveStock(User $user, JobWorkOrder $order): bool
    {
        return $user->can('job_work.move_stock') && $this->withinTenant($user, $order) && ! $order->isFinished();
    }

    public function cancel(User $user, JobWorkOrder $order): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $order) && ! $order->isFinished();
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function viewAudit(User $user, JobWorkOrder $order): bool
    {
        return $user->can('job_work.view_audit') && $this->view($user, $order);
    }
}
