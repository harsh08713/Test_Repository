<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Real concurrency for automatic posting (A3a), with separate PHP processes (each with its own database connection) acting at the same instant: an issued
 * invoice is put in the books **once** — five processes posting it at once (the invoice hook, the sweep, the screen's button…) make one sales voucher, all
 * five are handed that voucher, and the books hold one entry per line. The invoice's row lock and the locking read of a voucher with the same source decide;
 * `unique(source_type, source_id, source_event)` (and the voucher number) are the backstop — without the lock and the read the losers fail on the key.
 *
 * Commits to the test database (no wrapping transaction, which would hide the race) and cleans up after itself. The invoice is written straight to its
 * table with foreign key checks off: posting reads only the invoice's own row and lines, never its order or items.
 */

/** @return list<string> */
function runSalesPostingWorkers(int $companyId, int $invoiceId, int $count): array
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
        $running[] = [proc_open([PHP_BINARY, base_path('tests/Support/voucher_worker.php'), 'invoice', (string) $companyId, (string) $invoiceId, $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env), $pipes];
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
    $this->company = makeCompany('SP'.$this->tag);
    $this->location = makeLocation($this->company, 'S'.$this->tag);
    $c = $this->company->id;
    $now = now();
    $today = $now->toDateString();

    // The smallest world a sales voucher needs: a group, the accounts, an open year, the rules and the start — written straight to the tables.
    $group = DB::table('account_groups')->insertGetId(['company_id' => $c, 'code' => 'G'.$this->tag, 'name' => 'Group '.$this->tag, 'nature' => 'income', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $ledger = fn (string $n) => DB::table('ledgers')->insertGetId([
        'company_id' => $c, 'code' => $n.$this->tag, 'name' => "Account {$n} {$this->tag}", 'ledger_type' => 'general', 'account_group_id' => $group,
        'approval_status' => 'approved', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $this->customer = $ledger('CU');
    $sales = $ledger('SA');
    $cgst = $ledger('CG');
    $sgst = $ledger('SG');
    DB::table('financial_years')->insert(['company_id' => $c, 'label' => 'R'.$this->tag, 'starts_on' => $now->copy()->subMonths(2)->toDateString(), 'ends_on' => $now->copy()->addMonths(2)->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
    foreach (['sales' => $sales, 'output_cgst' => $cgst, 'output_sgst' => $sgst] as $rule => $id) {
        DB::table('posting_rules')->insert(['company_id' => $c, 'rule' => $rule, 'ledger_id' => $id, 'created_at' => $now, 'updated_at' => $now]);
    }
    DB::table('posting_setups')->insert(['company_id' => $c, 'auto_post_from' => $now->copy()->subMonth()->toDateString(), 'created_at' => $now, 'updated_at' => $now]);

    // ₹1,000 + 9 % CGST + 9 % SGST = ₹1,180
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    try {
        $this->invoice = DB::table('sales_invoices')->insertGetId([
            'company_id' => $c, 'location_id' => $this->location->id, 'invoice_number' => 'SI/'.$this->tag.'/1', 'invoice_date' => $today, 'due_date' => $today, 'sales_order_id' => 0,
            'price_date' => $today, 'customer_ledger_id' => $this->customer, 'assigned_to' => 0, 'party_name' => 'Race Customer', 'place_of_supply_state_id' => 0, 'supply_type' => 'intra',
            'status' => 'issued', 'taxable_total' => '1000.00', 'cgst_total' => '90.00', 'sgst_total' => '90.00', 'grand_total' => '1180.00', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('sales_invoice_items')->insert([
            'company_id' => $c, 'sales_invoice_id' => $this->invoice, 'sales_order_item_id' => 0, 'line_no' => 1, 'item_id' => 0, 'unit_id' => 0, 'item_name' => 'Race item',
            'quantity' => '1', 'list_rate' => '1000', 'rate' => '1000', 'gross_amount' => '1000.00', 'taxable_amount' => '1000.00', 'line_total' => '1180.00', 'created_at' => $now, 'updated_at' => $now,
        ]);
    } finally {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }
});

afterEach(function () {
    $id = $this->company->id;

    DB::table('ledger_entries')->where('company_id', $id)->delete();
    DB::table('voucher_lines')->where('company_id', $id)->delete();
    DB::table('vouchers')->where('company_id', $id)->delete();
    DB::table('sales_invoice_items')->where('company_id', $id)->delete();
    DB::table('sales_invoices')->where('company_id', $id)->delete();
    foreach (['posting_rules', 'posting_setups', 'financial_years', 'ledgers', 'account_groups', 'activity_log', 'company_user'] as $table) {
        DB::table($table)->where('company_id', $id)->delete();
    }

    DB::table('locations')->where('company_id', $id)->delete();
    DB::table('companies')->where('id', $id)->delete();
});

it('puts an invoice in the books once when several processes post it at the same moment', function () {
    $lines = runSalesPostingWorkers($this->company->id, $this->invoice, 5);

    $vouchers = DB::table('vouchers')->where('source_type', 'sales_invoice')->where('source_id', $this->invoice)->pluck('id');

    expect($vouchers)->toHaveCount(1, implode(' | ', $lines))
        ->and(collect($lines)->unique()->values()->all())->toBe(['OK voucher '.$vouchers[0].' posted'], implode(' | ', $lines))
        ->and(DB::table('voucher_lines')->where('voucher_id', $vouchers[0])->count())->toBe(4)
        ->and(DB::table('ledger_entries')->where('voucher_id', $vouchers[0])->count())->toBe(4)
        ->and((string) DB::table('ledger_entries')->where('voucher_id', $vouchers[0])->where('ledger_id', $this->customer)->value('debit'))->toBe('1180.00');
});
