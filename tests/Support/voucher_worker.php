<?php

/*
 * Worker for tests/Concurrency/VoucherConcurrencyTest: boots the application in its own PHP process and, at an agreed instant, either posts an approved
 * voucher or starts a reversal of a posted one — so several workers hit the same rule at the same moment.
 *
 *   php tests/Support/voucher_worker.php post    <companyId> <voucherId> <startAt>
 *   php tests/Support/voucher_worker.php reverse <companyId> <actorId> <voucherId> <startAt>
 *   php tests/Support/voucher_worker.php invoice <companyId> <invoiceId> <startAt>    (A3a: put an issued invoice in the books)
 *
 * Prints one line: "OK <what>", "REFUSED: <why>" when a rule said no, or "ERROR: <class>: <message>" for anything unexpected.
 */

use App\Models\User;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\Accounting\Services\VoucherPoster;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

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

    if ($mode === 'post') {
        [$companyId, $voucherId] = $args;
        $posted = app(TenantContext::class)->withCompany((int) $companyId, fn () => app(VoucherPoster::class)->post((int) $voucherId));

        echo 'OK '.($posted ? 'posted' : 'nothing to do'), PHP_EOL;
    } elseif ($mode === 'reverse') {
        [$companyId, $actorId, $voucherId] = $args;

        $reversal = app(TenantContext::class)->withCompany((int) $companyId, fn () => app(VoucherService::class)->reverse(
            Voucher::query()->findOrFail((int) $voucherId), now()->toDateString(), 'Reversed in a race test', User::query()->findOrFail((int) $actorId),
        ));

        echo 'OK '.$reversal->voucher_number, PHP_EOL;
    } elseif ($mode === 'invoice') {
        [$companyId, $invoiceId] = $args;
        $voucher = app(TenantContext::class)->withCompany((int) $companyId, fn () => app(SalesPosting::class)->postInvoice((int) $invoiceId));

        echo 'OK '.($voucher === null ? 'none' : 'voucher '.$voucher->getKey().($voucher->isPosted() ? ' posted' : ' not posted')), PHP_EOL;
    } else {
        throw new InvalidArgumentException("Unknown mode [{$mode}].");
    }
} catch (FieldRuleException $e) {
    echo 'REFUSED: '.$e->getMessage(), PHP_EOL;
} catch (Throwable $e) {
    echo 'ERROR: '.get_class($e).': '.$e->getMessage(), PHP_EOL;
    exit(1);
}
