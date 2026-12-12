<?php

namespace App\Modules\InstalledBase\Console;

use App\Modules\InstalledBase\Services\UpgradeOfferService;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Sent upgrade offers past their valid-until date with no answer become expired, company by company; their machines may go on another offer. Safe to run often. */
class ExpireUpgradeOffers extends Command
{
    protected $signature = 'installed-base:expire-offers';

    protected $description = 'Expire sent upgrade offers whose valid-until date has passed without an answer';

    public function handle(TenantContext $tenant, UpgradeOfferService $offers): int
    {
        $total = 0;

        foreach (Company::withoutGlobalScopes()->where('status', 'active')->pluck('id') as $companyId) {
            $total += (int) $tenant->withCompany((int) $companyId, fn () => $offers->expireDue(now()));
        }

        $this->info("Expired {$total} upgrade offer(s).");

        return self::SUCCESS;
    }
}
