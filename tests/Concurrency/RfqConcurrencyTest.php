<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/*
 * Real concurrency for awarding a request for quotation: five processes press "Make purchase orders" on the same request at the same instant. Exactly one may
 * make an order; the others are told it is already ordered. The request's row lock (taken before anything is read) is what makes them queue and lets each see
 * what the one before it committed — without it every process reads "sent" and makes its own order.
 *
 * Commits to the test database (no wrapping transaction, which would hide the race) and cleans up after itself.
 */

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);

    $this->tag = Str::upper(Str::random(5));
    $this->company = makeCompany('RF'.$this->tag);
    $this->location = makeLocation($this->company, 'F'.$this->tag);
    $this->actor = makeUser([], [$this->company]);
    $c = $this->company->id;
    $now = now();

    foreach (['rfq.view', 'rfq.award', 'purchase_order.view', 'purchase_order.create'] as $permission) {
        $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $unit = DB::table('units')->insertGetId(['company_id' => $c, 'code' => 'U'.$this->tag, 'name' => 'Unit '.$this->tag, 'decimal_allowed' => true, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $group = DB::table('item_groups')->insertGetId(['company_id' => $c, 'code' => 'G'.$this->tag, 'name' => 'Group '.$this->tag, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $item = DB::table('items')->insertGetId([
        'company_id' => $c, 'code' => 'I'.$this->tag, 'name' => 'Item '.$this->tag, 'item_group_id' => $group, 'base_unit_id' => $unit, 'hsn_code' => '7318', 'gst_rate' => 18,
        'approval_status' => 'approved', 'workflow_stage' => 'approved', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $accounts = DB::table('account_groups')->insertGetId(['company_id' => $c, 'code' => 'AG'.$this->tag, 'name' => 'Creditors '.$this->tag, 'nature' => 'liability', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $supplier = DB::table('ledgers')->insertGetId([
        'company_id' => $c, 'code' => 'S'.$this->tag, 'name' => 'Supplier '.$this->tag, 'ledger_type' => 'supplier', 'account_group_id' => $accounts,
        'approval_status' => 'approved', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ]);

    $this->rfq = DB::table('rfqs')->insertGetId([
        'company_id' => $c, 'location_id' => $this->location->id, 'rfq_number' => "RFQ/{$this->tag}/1", 'rfq_date' => $now->toDateString(), 'reply_by' => $now->toDateString(),
        'state' => 'sent', 'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $this->asked = DB::table('rfq_suppliers')->insertGetId([
        'company_id' => $c, 'rfq_id' => $this->rfq, 'supplier_ledger_id' => $supplier, 'supplier_name' => 'Supplier', 'state' => 'quoted', 'quote_date' => $now->toDateString(),
        'recorded_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $this->line = DB::table('rfq_items')->insertGetId([
        'company_id' => $c, 'rfq_id' => $this->rfq, 'line_no' => 1, 'item_id' => $item, 'unit_id' => $unit, 'item_name' => 'Item', 'quantity' => 100, 'base_quantity' => 100,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    DB::table('rfq_quote_lines')->insert(['company_id' => $c, 'rfq_supplier_id' => $this->asked, 'rfq_item_id' => $this->line, 'rate' => 4, 'lead_time_days' => 3, 'created_at' => $now, 'updated_at' => $now]);
});

afterEach(function () {
    $id = $this->company->id;

    foreach (['rfq_quote_lines', 'rfq_items', 'rfq_suppliers', 'rfqs', 'purchase_order_items', 'purchase_orders', 'ledgers', 'account_groups', 'items', 'item_groups', 'units', 'activity_log', 'number_series', 'company_user'] as $table) {
        DB::table($table)->where('company_id', $id)->delete();
    }

    DB::table('model_has_permissions')->where('model_id', $this->actor->id)->where('model_type', 'user')->delete();
    DB::table('location_user')->where('user_id', $this->actor->id)->delete();
    User::query()->whereKey($this->actor->id)->update(['default_company_id' => null]);
    DB::table('locations')->where('company_id', $id)->delete();
    DB::table('companies')->where('id', $id)->delete();
    DB::table('users')->where('id', $this->actor->id)->delete();
});

it('makes the purchase orders of a request once when several people award it at the same instant', function () {
    $env = array_merge(getenv(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.mysql.host'),
        'DB_PORT' => (string) config('database.connections.mysql.port'), 'DB_DATABASE' => config('database.connections.mysql.database'),
        'DB_USERNAME' => config('database.connections.mysql.username'), 'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    ]);
    $startAt = sprintf('%.6F', microtime(true) + 6.5);
    $args = array_map('strval', [$this->company->id, $this->actor->id, $this->rfq, $this->line, $this->asked]);

    $running = [];
    for ($i = 0; $i < 5; $i++) {
        $running[] = [proc_open([PHP_BINARY, base_path('tests/Support/rfq_worker.php'), ...$args, $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env), $pipes];
    }

    $lines = [];
    foreach ($running as [$process, $pipes]) {
        $stdout = trim(str_replace("\r", '', stream_get_contents($pipes[1])));
        $stderr = trim(stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $lines[] = $stdout !== '' ? $stdout : "ERROR: no output ({$stderr})";
    }

    $made = collect($lines)->filter(fn (string $l) => str_starts_with($l, 'OK '))->count();
    $told = collect($lines)->filter(fn (string $l) => str_starts_with($l, 'REFUSED:') && str_contains($l, 'already been ordered'))->count();

    expect($made)->toBe(1, implode(' | ', $lines))->and($told)->toBe(4, implode(' | ', $lines))
        ->and(DB::table('purchase_orders')->where('company_id', $this->company->id)->count())->toBe(1)
        ->and(DB::table('rfqs')->where('id', $this->rfq)->value('state'))->toBe('awarded')
        ->and((int) DB::table('rfq_suppliers')->where('id', $this->asked)->value('purchase_order_id'))->toBe((int) DB::table('purchase_orders')->where('company_id', $this->company->id)->value('id'));
});
