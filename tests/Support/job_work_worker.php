<?php

/*
 * Worker for tests/Concurrency: boots the application in its own PHP process and, at an agreed instant, sends material on a job work order or records a receipt — so several workers hit the
 * same order at the same moment.
 *
 *   php tests/Support/job_work_worker.php send <companyId> <actorId> <orderId> <lineId> <quantity> <entryKey> <startAt>
 *   php tests/Support/job_work_worker.php receive <companyId> <actorId> <orderId> <lineId> <goodQuantity> <entryKey> <startAt>
 *
 * Prints one line: "OK", "REFUSED: <why>" when a rule said no, or "ERROR: <class>: <message>" for anything unexpected.
 */

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Inventory\Exceptions\StockException;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\JobWork\Services\JobWorkService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = $argv[1] ?? '';
$args = array_slice($argv, 2);
$startAt = (float) array_pop($args);

try {
    DB::select('select 1');

    while (microtime(true) < $startAt) {
        usleep(200);
    }

    [$companyId, $actorId, $orderId, $lineId, $quantity, $key] = $args;

    app(TenantContext::class)->withCompany((int) $companyId, function () use ($mode, $actorId, $orderId, $lineId, $quantity, $key) {
        $order = JobWorkOrder::query()->findOrFail((int) $orderId);
        $actor = User::query()->findOrFail((int) $actorId);

        match ($mode) {
            'send' => app(JobWorkService::class)->dispatch($order, [(int) $lineId => ['quantity' => $quantity]], $key, $actor),
            'receive' => app(JobWorkService::class)->receive($order, ['good_quantity' => $quantity], $key, $actor),
            default => throw new InvalidArgumentException("Unknown mode [{$mode}]."),
        };
    });

    echo 'OK', PHP_EOL;
} catch (ValidationException $e) {
    echo 'REFUSED: '.collect($e->errors())->flatten()->first(), PHP_EOL;
} catch (FieldRuleException|StockException $e) {
    echo 'REFUSED: '.$e->getMessage(), PHP_EOL;
} catch (Throwable $e) {
    echo 'ERROR: '.get_class($e).': '.$e->getMessage(), PHP_EOL;
    exit(1);
}
