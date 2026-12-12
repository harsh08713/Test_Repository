<?php

namespace App\Modules\Tenders\Policies;

use App\Models\User;
use App\Modules\Shared\Enums\PermissionAction;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use App\Modules\Tenders\Models\Tender;
use Illuminate\Database\Eloquent\Model;

/**
 * Tenders, at the branches the person works in (a tender desk is shared by its branch). `tender.create` enters one; `tender.edit` prices a draft, keeps its
 * checklist, records the EMD, the submission, the results and the award; `tender.approve` decides a bid (never one's own: maker–checker). A pending or approved
 * bid is locked; before submission it can be re-opened for a change (reason, approved again). Nothing is deleted.
 */
class TenderPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'tender';
    }

    /** Change the bid itself (lines, prices, buyer, dates): a draft or sent-back bid that has not gone in. */
    public function update(User $user, Model $model): bool
    {
        return $model instanceof Tender && parent::update($user, $model) && $model->stage->isBeforeSubmission();
    }

    public function submit(User $user, Model $model): bool
    {
        return $model instanceof Tender && parent::submit($user, $model) && $model->stage->isBeforeSubmission();
    }

    /** Move it along, keep its checklist and competitors: an open tender of the person's branches. */
    public function work(User $user, Tender $tender): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $tender) && ! $tender->stage->isFinal();
    }

    /** Record the earnest money: paid, refunded, forfeited — also after the result (that is when it comes back). */
    public function recordEmd(User $user, Tender $tender): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $tender) && bccomp((string) $tender->emd_amount, '0', 2) > 0;
    }

    /** Re-open an approved bid that has not gone in yet, to change it (approved again afterwards). */
    public function reopen(User $user, Tender $tender): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $tender) && $tender->isApproved() && $tender->stage->isBeforeSubmission();
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function viewAudit(User $user, Tender $tender): bool
    {
        return $user->can('tender.view_audit') && $this->view($user, $tender);
    }
}
