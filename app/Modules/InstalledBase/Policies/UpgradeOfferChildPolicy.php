<?php

namespace App\Modules\InstalledBase\Policies;

use App\Modules\Shared\Policies\BaseDocumentPolicy;

/** An offer's lines are read and changed only through the offer (UpgradeOfferPolicy / UpgradeOfferService); this gives the model its permission form. */
class UpgradeOfferChildPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'upgrade_offer';
    }
}
