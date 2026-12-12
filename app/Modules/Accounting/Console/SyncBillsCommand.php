<?php

namespace App\Modules\Accounting\Console;

use App\Modules\Accounting\Services\BillBook;
use Illuminate\Console\Command;

/** The sweep behind the bills (A2): issued invoices without a bill, cancelled invoices whose bill is still live, approved returns not set against their invoice. Each is done once however often it runs. */
class SyncBillsCommand extends Command
{
    protected $signature = 'accounts:sync-bills {--company= : Only this company}';

    protected $description = 'Make the bills of issued invoices, cancel those of cancelled invoices and apply approved credit notes';

    public function handle(BillBook $bills): int
    {
        $company = $this->option('company');
        $done = $bills->sync(is_numeric($company) ? (int) $company : null);

        $this->info("Bills made: {$done['bills']}; bills of cancelled invoices cancelled: {$done['cancelled']}; credit notes applied: {$done['credit_notes']}");

        return self::SUCCESS;
    }
}
