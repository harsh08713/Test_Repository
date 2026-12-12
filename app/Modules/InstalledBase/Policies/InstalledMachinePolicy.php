<?php

namespace App\Modules\InstalledBase\Policies;

use App\Models\User;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\Shared\Enums\PermissionAction;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * Installed machines, at the branches the person works in. `installed_machine.create` records one; `installed_machine.edit` corrects it, marks it not working or
 * back in use, and retires it as replaced or scrapped (bought back is only an accepted upgrade offer's). Nothing is deleted.
 */
class InstalledMachinePolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'installed_machine';
    }

    public function update(User $user, Model $model): bool
    {
        return $model instanceof InstalledMachine && $this->allows($user, PermissionAction::Edit) && $this->withinTenant($user, $model) && $model->inService();
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }
}
