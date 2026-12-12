<?php

/*
 * Worker for tests/Concurrency/StockCountConcurrencyTest: boots the application in its own PHP process and, at an agreed instant, either posts an
 * approved stock count or starts a count of a whole branch — so several workers hit the same rule at the same moment.
 *
 *   php tests/Support/stock_count_worker.php post  <companyId> <countId> <startAt>
 *   php tests/Support/stock_count_worker.php start <companyId> <actorId> <locationId> <startAt>
 *
 * Prints one line: "OK <what>", "REFUSED: <why>" when a rule said no, or "ERROR: <class>: <message>" for anything unexpected.
 */

use App\Models\User;
use App\Modules\Inventory\Exceptions\StockException;
use App\Modules\Inventory\Services\StockCountPoster;
use App\Modules\Inventory\Services\StockCountService;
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
        [$companyId, $countId] = $args;
        $posted = app(TenantContext::class)->withCompany((int) $companyId, fn () => app(StockCountPoster::class)->post((int) $countId));

        echo 'OK '.($posted ? 'posted' : 'nothing to do'), PHP_EOL;
    } elseif ($mode === 'start') {
        [$companyId, $actorId, $locationId] = $args;

        $made = app(TenantContext::class)->withCompany((int) $companyId, fn () => app(StockCountService::class)->create(
            ['location_id' => $locationId, 'count_date' => today()->toDateString(), 'scope' => 'all'], User::query()->findOrFail((int) $actorId),
        ));

        echo 'OK '.DB::table('stock_count_lines')->where('stock_count_id', $made['count']->id)->count().' lines', PHP_EOL;
    } else {
        throw new InvalidArgumentException("Unknown mode [{$mode}].");
    }
} catch (StockException $e) {
    echo 'REFUSED: '.$e->getMessage(), PHP_EOL;
} catch (Throwable $e) {
    echo 'ERROR: '.get_class($e).': '.$e->getMessage(), PHP_EOL;
    exit(1);
}
