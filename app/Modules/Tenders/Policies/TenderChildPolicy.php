<?php

namespace App\Modules\Tenders\Policies;

use App\Modules\Shared\Policies\BaseDocumentPolicy;

/** A tender's lines are read and changed only through the tender (TenderPolicy / TenderService); this gives the model its permission form. */
class TenderChildPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'tender';
    }
}
