<?php

namespace App\Modules\Accounting\Console;

use App\Modules\Accounting\Services\CollectionNotices;
use Illuminate\Console\Command;

/** Tells salespeople, once per bill, about their customers' invoices that fell due unpaid. */
class CollectionNoticesCommand extends Command
{
    protected $signature = 'accounts:collection-notices';

    protected $description = 'Tell each salesperson about their customers’ invoices that fell due unpaid (once per invoice)';

    public function handle(CollectionNotices $notices): int
    {
        $this->info('People told: '.$notices->run());

        return self::SUCCESS;
    }
}
