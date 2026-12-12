<?php

namespace App\Modules\Portal\Services;

use App\Models\User;
use App\Modules\Portal\Models\PortalEvent;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * The one place a portal event is written. Many events happen before anyone is signed in (an invitation accepted, a refused sign-in), so the row is
 * written inside the account's own company context — never the visitor's choice.
 */
final class PortalLog
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function record(PortalUser $account, string $event, ?Model $subject = null, ?string $detail = null, ?User $staff = null): void
    {
        $this->tenant->withCompany((int) $account->company_id, function () use ($account, $event, $subject, $detail, $staff) {
            $row = new PortalEvent;
            $row->forceFill([
                'company_id' => (int) $account->company_id, 'portal_user_id' => $account->id, 'event' => mb_substr($event, 0, 30),
                'subject_type' => $subject?->getMorphClass(), 'subject_id' => $subject?->getKey(),
                'detail' => $detail === null ? null : mb_substr(trim((string) preg_replace('/\s+/u', ' ', $detail)), 0, 300),
                'staff_id' => $staff?->getKey(), 'ip' => request()->ip(), 'created_at' => now(),
            ])->save();
        });
    }
}
