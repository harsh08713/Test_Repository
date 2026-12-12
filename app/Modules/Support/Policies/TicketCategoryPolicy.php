<?php

namespace App\Modules\Support\Policies;

use App\Modules\Shared\Policies\BaseDocumentPolicy;

class TicketCategoryPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'ticket_category';
    }
}
