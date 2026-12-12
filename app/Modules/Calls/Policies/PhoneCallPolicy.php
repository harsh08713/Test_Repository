<?php

namespace App\Modules\Calls\Policies;

use App\Models\User;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallAccess;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/** Calls: the permission (`phone_call.*`) and, for one call, whose it is (CallAccess). A call is never edited or deleted, so those abilities are always no. */
class PhoneCallPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'phone_call';
    }

    public function view(User $user, Model $model): bool
    {
        return $model instanceof PhoneCall && $this->withinTenant($user, $model) && app(CallAccess::class)->sees($user, $model);
    }

    public function update(User $user, Model $model): bool
    {
        return false;
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }
}
