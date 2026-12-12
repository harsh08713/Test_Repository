<?php

namespace App\Modules\InstalledBase\Policies;

use App\Models\User;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\Shared\Enums\PermissionAction;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * Upgrade offers, at the branches the person works in. `upgrade_offer.create` makes one; `upgrade_offer.edit` changes a draft, sends an approved one, records the
 * customer's answer, cancels it and records the old machines collected; `upgrade_offer.approve` decides one (never one's own). A pending or approved offer is
 * locked. Nothing is deleted.
 */
class UpgradeOfferPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'upgrade_offer';
    }

    public function update(User $user, Model $model): bool
    {
        return $model instanceof UpgradeOffer && parent::update($user, $model) && $model->isOpen();
    }

    public function submit(User $user, Model $model): bool
    {
        return $model instanceof UpgradeOffer && parent::submit($user, $model) && $model->isOpen();
    }

    /** Send it, record the answer, cancel it, record a collection: an offer of the person's branches that is not over. */
    public function work(User $user, UpgradeOffer $offer): bool
    {
        return $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $offer) && in_array($offer->stage, ['open', 'sent', 'accepted'], true);
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function viewAudit(User $user, UpgradeOffer $offer): bool
    {
        return $user->can('upgrade_offer.view_audit') && $this->view($user, $offer);
    }
}
