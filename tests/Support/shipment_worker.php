<?php

/*
 * Worker for tests/Concurrency/ShipmentConcurrencyTest: boots the application in its own PHP process and, at an agreed instant, records a shipment as delivered.
 *
 *   php tests/Support/shipment_worker.php <companyId> <actorId> <shipmentId> <startAt>
 *
 * Prints one line: "OK", "REFUSED: <why>" or "ERROR: <class>: <message>".
 */

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Services\ShipmentService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $companyId, $actorId, $shipmentId, $startAt] = $argv;

try {
    DB::select('select 1');
    $actor = User::query()->findOrFail((int) $actorId);
    Auth::setUser($actor);

    app(TenantContext::class)->withCompany((int) $companyId, function () use ($shipmentId, $actor, $startAt) {
        $shipment = Shipment::query()->findOrFail((int) $shipmentId);   // read before the start, as a page would have

        while (microtime(true) < (float) $startAt) {
            usleep(200);
        }

        // each phone presses once: its own entry key
        app(ShipmentService::class)->track($shipment, ['status' => 'delivered', 'received_by' => 'Gate', 'entry_key' => (string) Str::uuid()], $actor, 'app');
    });

    echo 'OK', PHP_EOL;
} catch (ValidationException|FieldRuleException $e) {
    echo 'REFUSED: '.$e->getMessage(), PHP_EOL;
} catch (Throwable $e) {
    echo 'ERROR: '.get_class($e).': '.$e->getMessage(), PHP_EOL;
    exit(1);
}
