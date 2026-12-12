<?php

namespace App\Modules\Accounting\Console;

use App\Modules\Accounting\Services\SalesPosting;
use Illuminate\Console\Command;

/** The sweep of automatic posting (A3a): invoices, returns and cancellations that should be in the books and are not. Each is posted once however often it runs. */
class AutoPostCommand extends Command
{
    protected $signature = 'accounts:auto-post {--company= : One company only (its id)}';

    protected $description = 'Post to the books the sales invoices, returns and cancellations that are not there yet';

    public function handle(SalesPosting $posting): int
    {
        $company = $this->option('company');
        $done = $posting->sweep($company === null ? null : (int) $company);

        $this->info("Invoices posted: {$done['invoices']}, returns: {$done['returns']}, reversals of cancelled invoices: {$done['reversals']}");
        $done['waiting'] > 0 && $this->warn("Still waiting (see Accounts → Automatic posting for why): {$done['waiting']}");

        return self::SUCCESS;   // a document waiting for a rule or a year is not a failure of the run
    }
}
