<?php

namespace App\Modules\Calls\Policies;

use App\Modules\Shared\Policies\BaseDocumentPolicy;

class CallCheckPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'call_check';
    }
}
