<?php

namespace App\Modules\Portal\Policies;

use App\Models\User;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Shared\Tenancy\TenantContext;

/**
 * Staff and customer portal accounts. Seeing them is `portal_account.view` in the account's company; inviting `portal_account.create`; sending an invitation
 * again, changing, revoking and opening an account again is `portal_account.edit` for an account served by a branch the person works in.
 */
class PortalUserPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function viewAny(User $user): bool
    {
        return $user->can('portal_account.view');
    }

    public function view(User $user, PortalUser $account): bool
    {
        return $user->can('portal_account.view') && $this->tenant->userCanAccessCompany($user, (int) $account->company_id)
            && (int) $account->company_id === (int) $this->tenant->activeCompanyId();
    }

    public function create(User $user): bool
    {
        return $user->can('portal_account.create');
    }

    public function manage(User $user, PortalUser $account): bool
    {
        if (! $user->can('portal_account.edit') || ! $this->view($user, $account)) {
            return false;
        }

        $reach = $this->tenant->accessibleLocationIdsFor($user, (int) $account->company_id);

        return $reach === null || in_array((int) $account->location_id, $reach, true);
    }
}
