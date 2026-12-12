<?php

/*
 * Worker for tests/Concurrency/BillConcurrencyTest: boots the application in its own PHP process and, at an agreed instant, sets money on account against a
 * bill through BillBook::settle — so several workers hit the same bill (or the same money) at the same moment.
 *
 *   php tests/Support/bill_worker.php <companyId> <actorId> <ledgerId> <voucherLineId> <billId> <amount> <startAt>
 *
 * Prints one line: "OK settled", "REFUSED: <why>" when a rule said no, or "ERROR: <class>: <message>" for anything unexpected.
 */

use App\Models\User;
use App\Modules\Accounting\Services\BillBook;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$companyId, $actorId, $ledgerId, $lineId, $billId, $amount, $startAt] = array_slice($argv, 1);

try {
    DB::select('select 1');
    $actor = User::query()->findOrFail((int) $actorId);

    while (microtime(true) < (float) $startAt) {
        usleep(200);
    }

    app(TenantContext::class)->withCompany((int) $companyId, function () use ($actor, $ledgerId, $lineId, $billId, $amount) {
        Auth::setUser($actor);
        app(BillBook::class)->settle((int) $ledgerId, 'line', (int) $lineId, [(int) $billId => $amount], $actor);
    });

    echo 'OK settled', PHP_EOL;
} catch (FieldRuleException $e) {
    echo 'REFUSED: '.$e->getMessage(), PHP_EOL;
} catch (Throwable $e) {
    echo 'ERROR: '.get_class($e).': '.$e->getMessage(), PHP_EOL;
    exit(1);
}
