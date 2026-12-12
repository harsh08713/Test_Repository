<?php

namespace App\Modules\CRM\Console;

use App\Modules\CRM\Services\LeadAssigner;
use App\Modules\Shared\Services\Heartbeat;
use Illuminate\Console\Command;

/** Run by the scheduler every minute: gives the leads waiting in a branch's pool to the people on that branch's assignment rules (LeadAssigner). */
class AssignLeads extends Command
{
    protected $signature = 'crm:assign-leads';

    protected $description = 'Give new leads waiting in the pool to the people on the lead assignment rules (in turn, or the fewest open leads first)';

    public function handle(LeadAssigner $assigner): int
    {
        $this->info('Leads given out: '.$assigner->run());
        app(Heartbeat::class)->beat('crm:assign-leads');

        return self::SUCCESS;
    }
}
