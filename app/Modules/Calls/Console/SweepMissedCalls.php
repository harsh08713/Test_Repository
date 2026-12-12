<?php

namespace App\Modules\Calls\Console;

use App\Modules\Calls\Services\CallSweep;
use App\Modules\Shared\Services\Heartbeat;
use Illuminate\Console\Command;

/** Run by the scheduler every five minutes: stamps missed calls that were got through to, and tells people (then their managers) about the rest — once each. */
class SweepMissedCalls extends Command
{
    protected $signature = 'calls:missed';

    protected $description = 'Mark missed calls that were called back, and tell people (and later their managers) about the ones still to call back — once each';

    public function handle(CallSweep $sweep): int
    {
        $done = $sweep->run();

        $this->info("Missed calls got through to: {$done['returned']}; people told: {$done['alerted']}; managers told: {$done['escalated']}");
        app(Heartbeat::class)->beat('calls:missed');

        return self::SUCCESS;
    }
}
