<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/*
 * Real concurrency for a delivery: five phones press "Delivered" on the same shipment at the same instant. Exactly one step may be recorded; the others are told
 * the shipment is finished. The shipment's row lock (taken before its state is read) is what makes them queue — without it every process reads "out for delivery"
 * and records its own delivery.
 *
 * Commits to the test database (no wrapping transaction, which would hide the race) and cleans up after itself.
 */

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]);

    $this->tag = Str::upper(Str::random(5));
    $this->company = makeCompany('SH'.$this->tag);
    $this->location = makeLocation($this->company, 'S'.$this->tag);
    $this->driver = makeUser([], [$this->company]);
    $c = $this->company->id;
    $now = now();

    $this->driver->givePermissionTo(Permission::findOrCreate('shipment.deliver', 'web'));

    $accounts = DB::table('account_groups')->insertGetId(['company_id' => $c, 'code' => 'AG'.$this->tag, 'name' => 'Debtors '.$this->tag, 'nature' => 'asset', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $customer = DB::table('ledgers')->insertGetId([
        'company_id' => $c, 'code' => 'C'.$this->tag, 'name' => 'Customer '.$this->tag, 'ledger_type' => 'customer', 'account_group_id' => $accounts,
        'approval_status' => 'approved', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $carrier = DB::table('carriers')->insertGetId(['company_id' => $c, 'code' => 'V'.$this->tag, 'name' => 'Van', 'kind' => 'own_fleet', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $state = DB::table('states')->insertGetId(['company_id' => $c, 'code' => 'GJ', 'gst_code' => '24', 'name' => 'Gujarat', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $common = ['company_id' => $c, 'location_id' => $this->location->id, 'price_date' => $now->toDateString(), 'customer_ledger_id' => $customer, 'assigned_to' => $this->driver->id,
        'party_name' => 'Customer', 'place_of_supply_state_id' => $state, 'supply_type' => 'intra', 'created_at' => $now, 'updated_at' => $now];
    $order = DB::table('sales_orders')->insertGetId($common + ['so_number' => "SO/{$this->tag}/1", 'order_date' => $now->toDateString(), 'delivery_date' => $now->toDateString(), 'source_type' => 'direct']);
    $invoice = DB::table('sales_invoices')->insertGetId($common + [
        'invoice_number' => "SI/{$this->tag}/1", 'invoice_date' => $now->toDateString(), 'due_date' => $now->toDateString(), 'sales_order_id' => $order, 'source_key' => 'full', 'status' => 'issued',
    ]);
    $this->shipment = DB::table('shipments')->insertGetId([
        'company_id' => $c, 'location_id' => $this->location->id, 'shipment_number' => "SH/{$this->tag}/1", 'sales_invoice_id' => $invoice, 'customer_ledger_id' => $customer,
        'customer_name' => 'Customer', 'address_line1' => 'Plot 1', 'city' => 'Ahmedabad', 'pin_code' => '380001', 'carrier_id' => $carrier, 'driver_user_id' => $this->driver->id,
        'promised_by' => $now->toDateString(), 'status' => 'out_for_delivery', 'status_at' => $now->copy()->subHour(), 'dispatched_at' => $now->copy()->subHours(2),
        'created_at' => $now, 'updated_at' => $now,
    ]);
});

afterEach(function () {
    $id = $this->company->id;

    foreach (['shipment_events', 'shipments', 'sales_invoices', 'sales_orders', 'states', 'carriers', 'ledgers', 'account_groups', 'activity_log', 'number_series', 'company_user'] as $table) {
        DB::table($table)->where('company_id', $id)->delete();
    }

    DB::table('model_has_permissions')->where('model_id', $this->driver->id)->where('model_type', 'user')->delete();
    DB::table('location_user')->where('user_id', $this->driver->id)->delete();
    User::query()->whereKey($this->driver->id)->update(['default_company_id' => null]);
    DB::table('locations')->where('company_id', $id)->delete();
    DB::table('companies')->where('id', $id)->delete();
    DB::table('users')->where('id', $this->driver->id)->delete();
});

it('records a delivery once when several phones mark it delivered at the same instant', function () {
    $env = array_merge(getenv(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.mysql.host'),
        'DB_PORT' => (string) config('database.connections.mysql.port'), 'DB_DATABASE' => config('database.connections.mysql.database'),
        'DB_USERNAME' => config('database.connections.mysql.username'), 'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    ]);
    $startAt = sprintf('%.6F', microtime(true) + 6.5);
    $args = array_map('strval', [$this->company->id, $this->driver->id, $this->shipment]);

    $running = [];
    for ($i = 0; $i < 5; $i++) {
        $running[] = [proc_open([PHP_BINARY, base_path('tests/Support/shipment_worker.php'), ...$args, $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env), $pipes];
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

    $made = collect($lines)->filter(fn (string $l) => $l === 'OK')->count();
    $told = collect($lines)->filter(fn (string $l) => str_starts_with($l, 'REFUSED:') && str_contains($l, 'nothing more'))->count();

    expect($made)->toBe(1, implode(' | ', $lines))->and($told)->toBe(4, implode(' | ', $lines))
        ->and(DB::table('shipment_events')->where('shipment_id', $this->shipment)->where('status', 'delivered')->count())->toBe(1)
        ->and(DB::table('shipments')->where('id', $this->shipment)->value('status'))->toBe('delivered');
});
