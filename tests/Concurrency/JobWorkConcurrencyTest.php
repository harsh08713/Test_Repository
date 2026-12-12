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
 * Real concurrency for job work, with separate PHP processes acting at the same instant. The order plans 100 of one input, one input per processed unit, and the company allows 5 % over (105).
 *
 *  - Sending: six processes each send 30 (each with its own entry key). The order row lock makes them take turns, so **three** succeed (90) and three are told only 15 more may be sent.
 *  - Receiving: with 100 sent, six processes each receive 30 good units. **Three** succeed (90) and three are told the material can make only 15 more — never more processed units than
 *    the material that is out can make, and the stock of the processed item matches the receipts.
 *  - The same entry from six processes (a double click, a retried request) is one entry and one stock movement.
 *
 * Commits to the test database (no wrapping transaction, which would hide the race) and cleans up after itself.
 */

/** @return list<string> */
function runJobWorkWorkers(string $mode, int $count, int $companyId, int $actorId, int $orderId, int $lineId, string $quantity, callable $key): array
{
    $env = array_merge(getenv(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.mysql.host'),
        'DB_PORT' => (string) config('database.connections.mysql.port'), 'DB_DATABASE' => config('database.connections.mysql.database'),
        'DB_USERNAME' => config('database.connections.mysql.username'), 'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    ]);

    $startAt = sprintf('%.6F', microtime(true) + 4.0 + $count * 0.5);
    $running = [];

    foreach (range(1, $count) as $n) {
        $running[] = [proc_open([PHP_BINARY, base_path('tests/Support/job_work_worker.php'), $mode, (string) $companyId, (string) $actorId, (string) $orderId, (string) $lineId, $quantity, $key($n), $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env), $pipes];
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
    $this->company = makeCompany('TJ'.$this->tag);
    $this->location = makeLocation($this->company, 'J'.$this->tag);
    $this->actor = makeUser([], [$this->company]);
    $c = $this->company->id;
    $now = now();

    // The smallest world job work needs, written straight to the tables.
    $unit = DB::table('units')->insertGetId(['company_id' => $c, 'code' => 'U'.$this->tag, 'name' => 'Unit '.$this->tag, 'decimal_allowed' => true, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $group = DB::table('item_groups')->insertGetId(['company_id' => $c, 'code' => 'G'.$this->tag, 'name' => 'Group '.$this->tag, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $item = fn (string $name) => DB::table('items')->insertGetId([
        'company_id' => $c, 'name' => $name.' '.$this->tag, 'item_group_id' => $group, 'base_unit_id' => $unit, 'hsn_code' => '7318', 'gst_rate' => 18,
        'approval_status' => 'approved', 'workflow_stage' => 'approved', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $this->inputId = $item('Black bolt');
    $this->outputId = $item('Plated bolt');
    $accounts = DB::table('account_groups')->insertGetId(['company_id' => $c, 'code' => 'A'.$this->tag, 'name' => 'Creditors '.$this->tag, 'nature' => 'liability', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $supplier = DB::table('ledgers')->insertGetId([
        'company_id' => $c, 'code' => 'S'.$this->tag, 'ledger_type' => 'supplier', 'name' => 'Platers '.$this->tag, 'account_group_id' => $accounts, 'approval_status' => 'approved', 'status' => 'active',
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $this->order = fn (string $state) => DB::table('job_work_orders')->insertGetId([
        'company_id' => $c, 'location_id' => $this->location->id, 'order_number' => 'JW/'.$this->tag.'/'.$state, 'order_date' => $now->toDateString(), 'expected_date' => $now->toDateString(),
        'supplier_ledger_id' => $supplier, 'supplier_name' => 'Platers', 'process' => 'Plating', 'output_item_id' => $this->outputId, 'output_item_name' => 'Plated bolt',
        'expected_quantity' => 100, 'rate' => 1, 'state' => $state, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $this->line = fn (int $orderId) => DB::table('job_work_lines')->insertGetId([
        'company_id' => $c, 'job_work_order_id' => $orderId, 'line_no' => 1, 'item_id' => $this->inputId, 'item_name' => 'Black bolt', 'planned_quantity' => 100, 'per_output' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);

    app(TenantContext::class)->withCompany($c, fn () => app(StockService::class)
        ->receive(Item::withoutGlobalScopes(Tenancy::SCOPES)->findOrFail($this->inputId), $this->location->id, '1000', '4', null, 'race', 1, 1));

    foreach (['job_work.view', 'job_work.move_stock'] as $permission) {
        $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
});

afterEach(function () {
    $id = $this->company->id;

    foreach (['job_work_entry_lines', 'job_work_entries', 'job_work_lines', 'job_work_orders', 'ledgers', 'account_groups', 'item_cost_history', 'stock_movements', 'stock_balances', 'batches', 'items', 'item_groups', 'units',
        'activity_log', 'number_series', 'company_user'] as $table) {
        DB::table($table)->where('company_id', $id)->delete();
    }

    DB::table('model_has_permissions')->where('model_id', $this->actor->id)->where('model_type', 'user')->delete();
    DB::table('location_user')->where('user_id', $this->actor->id)->delete();
    User::query()->whereKey($this->actor->id)->update(['default_company_id' => null]);
    DB::table('locations')->where('company_id', $id)->delete();
    DB::table('companies')->where('id', $id)->delete();
    DB::table('users')->where('id', $this->actor->id)->delete();
});

it('never lets several people send more than an order allows, however many press at the same moment', function () {
    $order = ($this->order)('draft');
    $line = ($this->line)($order);

    $lines = runJobWorkWorkers('send', 6, $this->company->id, $this->actor->id, $order, $line, '30', fn (int $n) => 'send-key-'.$n.'-'.$this->tag);

    $ok = collect($lines)->filter(fn ($l) => $l === 'OK')->count();
    $refused = collect($lines)->filter(fn ($l) => str_starts_with($l, 'REFUSED:') && str_contains($l, 'at most 15'))->count();

    expect($ok)->toBe(3, implode(' | ', $lines))->and($refused)->toBe(3, implode(' | ', $lines))
        ->and((string) DB::table('job_work_entry_lines')->where('job_work_line_id', $line)->where('movement', 'sent')->sum('quantity'))->toBe('90.000')
        ->and((string) DB::table('stock_balances')->where('company_id', $this->company->id)->where('item_id', $this->inputId)->value('quantity'))->toBe('910.000')
        ->and(DB::table('stock_movements')->where('company_id', $this->company->id)->where('movement_type', 'issue')->count())->toBe(3);
});

it('never receives more processed units than the material that is out can make', function () {
    $order = ($this->order)('draft');
    $line = ($this->line)($order);
    expect(runJobWorkWorkers('send', 1, $this->company->id, $this->actor->id, $order, $line, '100', fn () => 'send-all-'.$this->tag))->toBe(['OK']);

    $lines = runJobWorkWorkers('receive', 6, $this->company->id, $this->actor->id, $order, $line, '30', fn (int $n) => 'recv-key-'.$n.'-'.$this->tag);

    $ok = collect($lines)->filter(fn ($l) => $l === 'OK')->count();
    $refused = collect($lines)->filter(fn ($l) => str_starts_with($l, 'REFUSED:') && str_contains($l, 'at most 15'))->count();

    expect($ok)->toBe(3, implode(' | ', $lines))->and($refused)->toBe(3, implode(' | ', $lines))
        ->and((string) DB::table('job_work_entries')->where('job_work_order_id', $order)->where('kind', 'receipt')->sum('good_quantity'))->toBe('90.000')
        ->and((string) DB::table('stock_balances')->where('company_id', $this->company->id)->where('item_id', $this->outputId)->value('quantity'))->toBe('90.000');
});

it('makes one entry when the same dispatch arrives from several processes at once', function () {
    $order = ($this->order)('draft');
    $line = ($this->line)($order);

    $lines = runJobWorkWorkers('send', 6, $this->company->id, $this->actor->id, $order, $line, '30', fn () => 'same-key-'.$this->tag);

    expect(collect($lines)->reject(fn ($l) => $l === 'OK')->all())->toBe([], implode(' | ', $lines))
        ->and(DB::table('job_work_entries')->where('job_work_order_id', $order)->count())->toBe(1)
        ->and(DB::table('stock_movements')->where('company_id', $this->company->id)->where('movement_type', 'issue')->count())->toBe(1)
        ->and((string) DB::table('stock_balances')->where('company_id', $this->company->id)->where('item_id', $this->inputId)->value('quantity'))->toBe('970.000');
});
