<?php

use App\Models\User;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Masters\Models\Item;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/*
 * Real concurrency for stock counts, with separate PHP processes (each with its own database connection) acting at the same instant:
 *
 *  - An approved count posts its difference **once**: five processes posting it at once — one posts, four find it done, and the stock ledger has one
 *    movement per line with a difference. The count's row lock and `posted_at` decide who posts; StockService's per-line key and the ledger's unique key
 *    are the backstops.
 *  - A stock pool is on **one open count**: five processes starting a count of the whole branch at once — one gets every line, four are told it is all on
 *    another open count (a refusal a person understands, not a database error). The branch's row lock and the locking reads decide; the unique key on
 *    open lines is the backstop.
 *
 * Commits to the test database (no wrapping transaction, which would hide the race) and cleans up after itself.
 */

/** @return list<string> */
function runStockCountWorkers(string $mode, array $args, int $count): array
{
    $env = array_merge(getenv(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.mysql.host'),
        'DB_PORT' => (string) config('database.connections.mysql.port'), 'DB_DATABASE' => config('database.connections.mysql.database'),
        'DB_USERNAME' => config('database.connections.mysql.username'), 'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    ]);

    $startAt = sprintf('%.6F', microtime(true) + 4.0 + $count * 0.5);

    $running = [];
    for ($i = 0; $i < $count; $i++) {
        $running[] = [proc_open([PHP_BINARY, base_path('tests/Support/stock_count_worker.php'), $mode, ...$args, $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env), $pipes];
    }

    $lines = [];
    foreach ($running as [$process, $pipes]) {
        $stdout = trim(str_replace("\r", '', stream_get_contents($pipes[1])));
        $stderr = trim(stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $lines[] = $stdout !== '' ? $stdout : 'ERROR: no output'.($stderr !== '' ? " (stderr: {$stderr})" : '');
    }

    return $lines;
}

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);

    $this->tag = Str::upper(Str::random(5));
    $this->company = makeCompany('SC'.$this->tag);
    $this->location = makeLocation($this->company, 'C'.$this->tag);
    $this->actor = makeUser([], [$this->company]);
    $c = $this->company->id;
    $now = now();

    foreach (['stock_count.view', 'stock_count.create', 'stock_count.edit'] as $permission) {
        $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    // The smallest world a count needs, written straight to the tables: three items with stock at one branch.
    $unit = DB::table('units')->insertGetId(['company_id' => $c, 'code' => 'U'.$this->tag, 'name' => 'Unit '.$this->tag, 'decimal_allowed' => true, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $group = DB::table('item_groups')->insertGetId(['company_id' => $c, 'code' => 'G'.$this->tag, 'name' => 'Group '.$this->tag, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $this->items = [];

    foreach (['A', 'B', 'C'] as $i => $letter) {
        $this->items[$letter] = DB::table('items')->insertGetId([
            'company_id' => $c, 'code' => "I{$letter}{$this->tag}", 'name' => "Item {$letter} {$this->tag}", 'item_group_id' => $group, 'base_unit_id' => $unit, 'hsn_code' => '7318', 'gst_rate' => 18,
            'approval_status' => 'approved', 'workflow_stage' => 'approved', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);

        app(TenantContext::class)->withCompany($c, fn () => app(StockService::class)
            ->receive(Item::withoutGlobalScopes(Tenancy::SCOPES)->findOrFail($this->items[$letter]), $this->location->id, '100', '10', null, 'race', 1, $i + 1));
    }

    $this->movements = fn () => DB::table('stock_movements')->where('company_id', $c)->where('source_type', 'stock_count');
});

afterEach(function () {
    $id = $this->company->id;

    foreach (['stock_count_lines', 'stock_counts', 'item_cost_history', 'stock_movements', 'stock_balances', 'items', 'item_groups', 'units', 'activity_log', 'approvals', 'number_series', 'company_user'] as $table) {
        DB::table($table)->where('company_id', $id)->delete();
    }

    DB::table('model_has_permissions')->where('model_id', $this->actor->id)->where('model_type', 'user')->delete();
    DB::table('location_user')->where('user_id', $this->actor->id)->delete();
    User::query()->whereKey($this->actor->id)->update(['default_company_id' => null]);
    DB::table('locations')->where('company_id', $id)->delete();
    DB::table('companies')->where('id', $id)->delete();
    DB::table('users')->where('id', $this->actor->id)->delete();
});

it('posts an approved count once when several processes post it at the same moment', function () {
    $c = $this->company->id;
    $now = now();
    $count = DB::table('stock_counts')->insertGetId([
        'company_id' => $c, 'location_id' => $this->location->id, 'count_number' => "SC/{$this->tag}/1", 'count_date' => $now->toDateString(), 'scope' => 'all', 'blind' => true,
        'stage' => 'review', 'state' => 'open', 'snapshot_at' => $now, 'approval_status' => 'approved', 'approved_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);

    foreach (['A' => '97', 'B' => '104', 'C' => '100'] as $letter => $counted) {
        DB::table('stock_count_lines')->insert([
            'company_id' => $c, 'stock_count_id' => $count, 'location_id' => $this->location->id, 'item_id' => $this->items[$letter], 'batch_key' => 0, 'item_name' => "Item {$letter}",
            'book_quantity' => 100, 'book_taken_at' => $now, 'unit_cost' => 10, 'counted_quantity' => $counted, 'open_flag' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $lines = runStockCountWorkers('post', [(string) $c, (string) $count], 5);

    $posted = collect($lines)->filter(fn (string $l) => $l === 'OK posted')->count();
    $idle = collect($lines)->filter(fn (string $l) => $l === 'OK nothing to do')->count();
    $balance = fn (string $letter) => (string) DB::table('stock_balances')->where('company_id', $c)->where('item_id', $this->items[$letter])->value('quantity');

    expect($posted)->toBe(1, implode(' | ', $lines))->and($idle)->toBe(4, implode(' | ', $lines))
        ->and(($this->movements)()->count())->toBe(2)
        ->and($balance('A'))->toBe('97.000')->and($balance('B'))->toBe('104.000')->and($balance('C'))->toBe('100.000')
        ->and(DB::table('stock_counts')->where('id', $count)->value('posted_at'))->not->toBeNull()
        ->and(DB::table('stock_count_lines')->where('stock_count_id', $count)->whereNotNull('open_flag')->count())->toBe(0);
});

it('puts each stock pool on one count when several people start a count of the whole branch at the same moment', function () {
    $lines = runStockCountWorkers('start', [(string) $this->company->id, (string) $this->actor->id, (string) $this->location->id], 5);

    $started = collect($lines)->filter(fn (string $l) => $l === 'OK 3 lines')->count();
    $told = collect($lines)->filter(fn (string $l) => str_starts_with($l, 'REFUSED:') && str_contains($l, 'already on another open count'))->count();
    $perPool = DB::table('stock_count_lines')->where('company_id', $this->company->id)->where('open_flag', 1)->groupBy('item_id', 'batch_key')->selectRaw('count(*) as n')->pluck('n');

    expect($started)->toBe(1, implode(' | ', $lines))->and($told)->toBe(4, implode(' | ', $lines))
        ->and($perPool->count())->toBe(3)->and($perPool->every(fn ($n) => (int) $n === 1))->toBeTrue()
        ->and(DB::table('stock_counts')->where('company_id', $this->company->id)->count())->toBe(1);   // the refused ones gave their number back
});
