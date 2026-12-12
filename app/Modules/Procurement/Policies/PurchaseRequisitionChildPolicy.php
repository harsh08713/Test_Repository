<?php

namespace App\Modules\Procurement\Policies;

use App\Modules\Shared\Policies\BaseDocumentPolicy;

/** A requisition's lines are read and changed only through the requisition (PurchaseRequisitionPolicy / PurchaseRequisitionService); this gives the model its permission form. */
class PurchaseRequisitionChildPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'purchase_requisition';
    }
}
