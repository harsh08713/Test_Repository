<?php

namespace App\Modules\Commission\Policies;

use App\Models\User;
use App\Modules\Shared\Enums\PermissionAction;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * Commission runs hold everyone's payout, so a run itself is seen only with `commission.view_all` (Accounts, Finance); a salesperson sees their own share on *My commission*. Calculating is
 * `commission.create`; approving is `commission.approve` (maker–checker through the approval engine). A run is never edited or deleted.
 */
class CommissionRunPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'commission';
    }

    public function viewAny(User $user): bool
    {
        return $this->allows($user, PermissionAction::View) && $user->can('commission.view_all');
    }

    public function view(User $user, Model $model): bool
    {
        return parent::view($user, $model) && $user->can('commission.view_all');
    }

    public function update(User $user, Model $model): bool
    {
        return false;
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    /** Send a run for approval: the right to calculate one, on a run still current and not yet decided. */
    public function submit(User $user, Model $model): bool
    {
        return $this->allows($user, PermissionAction::Create) && $user->can('commission.view_all') && $this->withinTenant($user, $model)
            && $model->getAttribute('state') === 'current' && (! method_exists($model, 'isEditableByWorkflow') || $model->isEditableByWorkflow());
    }

    public function approve(User $user, Model $model): bool
    {
        return parent::approve($user, $model) && $user->can('commission.view_all');
    }
}
