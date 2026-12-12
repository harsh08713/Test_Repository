<?php

namespace App\Modules\Procurement\Policies;

use App\Modules\Shared\Policies\BaseDocumentPolicy;

/** A request's lines, suppliers and quoted prices are read and written only through the request (RfqPolicy / RfqService); this gives the models their permission form. */
class RfqChildPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'rfq';
    }
}
