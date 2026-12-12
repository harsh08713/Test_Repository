<?php

/*
 * Worker for tests/Concurrency/RfqConcurrencyTest: boots the application in its own PHP process and, at an agreed instant, awards a request for quotation
 * (one line to one supplier), which makes a purchase order.
 *
 *   php tests/Support/rfq_worker.php <companyId> <actorId> <rfqId> <rfqLineId> <rfqSupplierId> <startAt>
 *
 * Prints one line: "OK <po number>", "REFUSED: <why>" or "ERROR: <class>: <message>".
 */

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Services\RfqService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $companyId, $actorId, $rfqId, $lineId, $supplierId, $startAt] = $argv;

try {
    DB::select('select 1');
    $actor = User::query()->findOrFail((int) $actorId);
    Auth::setUser($actor);

    $orders = app(TenantContext::class)->withCompany((int) $companyId, function () use ($rfqId, $lineId, $supplierId, $actor, $startAt) {
        $rfq = Rfq::query()->findOrFail((int) $rfqId);   // read before the start, as a page would have

        while (microtime(true) < (float) $startAt) {
            usleep(200);
        }

        return app(RfqService::class)->award($rfq, [(int) $lineId => $supplierId], [], $actor);
    });

    echo 'OK '.implode(',', array_map(fn ($o) => $o->po_number, $orders)), PHP_EOL;
} catch (ValidationException|FieldRuleException $e) {
    echo 'REFUSED: '.$e->getMessage(), PHP_EOL;
} catch (Throwable $e) {
    echo 'ERROR: '.get_class($e).': '.$e->getMessage(), PHP_EOL;
    exit(1);
}
