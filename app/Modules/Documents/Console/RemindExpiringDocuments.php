<?php

namespace App\Modules\Documents\Console;

use App\Modules\Documents\Services\DocumentExpiry;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Console\Command;

/** Tells people about documents that are about to run out (once per "valid until" date). Safe to run twice at once. */
class RemindExpiringDocuments extends Command
{
    protected $signature = 'documents:expiry-reminders';

    protected $description = 'Tell the people who added them about certificates, licences and agreements that are about to run out';

    public function handle(DocumentExpiry $expiry, TenantContext $tenant): int
    {
        $count = 0;

        foreach (Company::withoutGlobalScopes(Tenancy::SCOPES)->pluck('id') as $companyId) {
            $count += $tenant->withCompany((int) $companyId, fn () => $expiry->run());
        }

        $this->info('Documents told about: '.$count);

        return self::SUCCESS;
    }
}
