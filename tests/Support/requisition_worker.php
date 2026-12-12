<?php

/*
 * Worker for tests/Concurrency/RequisitionConcurrencyTest: boots the application in its own PHP process and, at an agreed instant, makes a purchase order
 * against a requisition line.
 *
 *   php tests/Support/requisition_worker.php <companyId> <actorId> <locationId> <supplierId> <itemId> <unitId> <requisitionLineId> <quantity> <startAt>
 *
 * Prints one line: "OK <po number>", "REFUSED: <why>" or "ERROR: <class>: <message>".
 */

use App\Models\User;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $companyId, $actorId, $locationId, $supplierId, $itemId, $unitId, $lineId, $quantity, $startAt] = $argv;

try {
    DB::select('select 1');
    $actor = User::query()->findOrFail((int) $actorId);
    Auth::setUser($actor);

    while (microtime(true) < (float) $startAt) {
        usleep(200);
    }

    $po = app(TenantContext::class)->withCompany((int) $companyId, fn () => app(PurchaseOrderService::class)->create([
        'location_id' => $locationId, 'supplier_ledger_id' => $supplierId,
        'items' => [['item_id' => $itemId, 'unit_id' => $unitId, 'quantity' => $quantity, 'rate' => '4', 'requisition_item_id' => $lineId]],
    ], $actor));

    echo 'OK '.$po->po_number, PHP_EOL;
} catch (ValidationException $e) {
    echo 'REFUSED: '.$e->getMessage(), PHP_EOL;
} catch (Throwable $e) {
    echo 'ERROR: '.get_class($e).': '.$e->getMessage(), PHP_EOL;
    exit(1);
}
