<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/*
 * Real concurrency for receivables (A2), with separate PHP processes (each with its own database connection) acting at the same instant:
 *
 *  - A bill is never settled beyond what is due: five people set five different receipts against the same ₹1,000 bill at once, each for ₹600 — one is set,
 *    four are told only ₹400 can go against it. The party's row lock (taken first) and the locking reads of what is due decide.
 *  - Money is never set against more than it is: five people set the same ₹600 receipt against five different bills at once — one is set, four are told
 *    nothing of it is on account any more.
 *
 * Commits to the test database (no wrapping transaction, which would hide the race) and cleans up after itself.
 */

/** @return list<string> */
function runBillWorkers(array $argsPerWorker): array
{
    $env = array_merge(getenv(), [
        'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => config('database.connections.mysql.host'),
        'DB_PORT' => (string) config('database.connections.mysql.port'), 'DB_DATABASE' => config('database.connections.mysql.database'),
        'DB_USERNAME' => config('database.connections.mysql.username'), 'DB_PASSWORD' => (string) config('database.connections.mysql.password'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    ]);

    $startAt = sprintf('%.6F', microtime(true) + 4.0 + count($argsPerWorker) * 0.5);
    $running = [];

    foreach ($argsPerWorker as $args) {
        $running[] = [proc_open([PHP_BINARY, base_path('tests/Support/bill_worker.php'), ...$args, $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env), $pipes];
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
    $this->company = makeCompany('BC'.$this->tag);
    $this->location = makeLocation($this->company, 'B'.$this->tag);
    $this->actor = makeUser([], [$this->company]);
    $c = $this->company->id;
    $now = now();

    foreach (['outstanding.view', 'outstanding.edit'] as $permission) {
        $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    // The smallest world settling needs, written straight to the tables: a customer, a bank, an open year, posted receipts and open bills.
    $group = DB::table('account_groups')->insertGetId(['company_id' => $c, 'code' => 'G'.$this->tag, 'name' => 'Group '.$this->tag, 'nature' => 'asset', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $ledger = fn (string $n, string $type) => DB::table('ledgers')->insertGetId([
        'company_id' => $c, 'code' => $n.$this->tag, 'name' => "Account {$n} {$this->tag}", 'ledger_type' => $type, 'account_group_id' => $group,
        'approval_status' => 'approved', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $this->customer = $ledger('C', 'customer');
    $bank = $ledger('B', 'bank');
    $year = DB::table('financial_years')->insertGetId(['company_id' => $c, 'label' => 'R'.$this->tag, 'starts_on' => $now->copy()->subMonths(2)->toDateString(), 'ends_on' => $now->copy()->addMonths(2)->toDateString(), 'created_at' => $now, 'updated_at' => $now]);

    // a posted receipt of ₹600 from the customer, nothing of it set against a bill: the customer's line
    $this->receipt = function () use ($c, $now, $year, $bank) {
        $id = DB::table('vouchers')->insertGetId([
            'company_id' => $c, 'location_id' => $this->location->id, 'voucher_type' => 'receipt', 'voucher_number' => 'RV/'.$this->tag.'/'.Str::random(4), 'head_ledger_id' => $bank,
            'voucher_date' => $now->toDateString(), 'financial_year_id' => $year, 'total_amount' => '600.00',
            'approval_status' => 'approved', 'approved_at' => $now, 'posted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('voucher_lines')->insert(['company_id' => $c, 'voucher_id' => $id, 'line_no' => 1, 'ledger_id' => $bank, 'debit' => '600.00', 'credit' => '0.00', 'created_at' => $now, 'updated_at' => $now]);

        return DB::table('voucher_lines')->insertGetId(['company_id' => $c, 'voucher_id' => $id, 'line_no' => 2, 'ledger_id' => $this->customer, 'debit' => '0.00', 'credit' => '600.00', 'bill_mode' => 'on_account', 'created_at' => $now, 'updated_at' => $now]);
    };
    $this->bill = fn (string $n) => DB::table('bills')->insertGetId([
        'company_id' => $c, 'location_id' => $this->location->id, 'ledger_id' => $this->customer, 'side' => 'receivable', 'bill_number' => 'SI/'.$this->tag.'/'.$n,
        'bill_date' => $now->toDateString(), 'due_date' => $now->toDateString(), 'amount' => '1000.00', 'is_opening' => 0, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $this->worker = fn (int $line, int $bill) => [(string) $c, (string) $this->actor->id, (string) $this->customer, (string) $line, (string) $bill, '600'];
});

afterEach(function () {
    $id = $this->company->id;

    DB::table('bill_allocations')->where('company_id', $id)->delete();
    DB::table('bills')->where('company_id', $id)->delete();
    DB::table('voucher_lines')->where('company_id', $id)->delete();
    foreach (['vouchers', 'financial_years', 'ledgers', 'account_groups', 'activity_log', 'company_user'] as $table) {
        DB::table($table)->where('company_id', $id)->delete();
    }

    DB::table('model_has_permissions')->where('model_id', $this->actor->id)->where('model_type', 'user')->delete();
    DB::table('location_user')->where('user_id', $this->actor->id)->delete();
    User::query()->whereKey($this->actor->id)->update(['default_company_id' => null]);
    DB::table('locations')->where('company_id', $id)->delete();
    DB::table('companies')->where('id', $id)->delete();
    DB::table('users')->where('id', $this->actor->id)->delete();
});

it('never settles a bill beyond what is due when five receipts are set against it at the same moment', function () {
    $bill = ($this->bill)('1');
    $lines = runBillWorkers(array_map(fn () => ($this->worker)(($this->receipt)(), $bill), range(1, 5)));

    $set = collect($lines)->filter(fn (string $l) => $l === 'OK settled')->count();
    $told = collect($lines)->filter(fn (string $l) => str_starts_with($l, 'REFUSED:') && str_contains($l, '400.00'))->count();

    expect($set)->toBe(1, implode(' | ', $lines))->and($told)->toBe(4, implode(' | ', $lines))
        ->and((string) DB::table('bill_allocations')->where('bill_id', $bill)->sum('amount'))->toBe('600.00');
});

it('never sets the same money against more than it is when five people use it at the same moment', function () {
    $line = ($this->receipt)();
    $lines = runBillWorkers(array_map(fn (int $n) => ($this->worker)($line, ($this->bill)((string) $n)), range(1, 5)));

    $set = collect($lines)->filter(fn (string $l) => $l === 'OK settled')->count();
    $told = collect($lines)->filter(fn (string $l) => str_starts_with($l, 'REFUSED:') && str_contains($l, 'still on account'))->count();

    expect($set)->toBe(1, implode(' | ', $lines))->and($told)->toBe(4, implode(' | ', $lines))
        ->and((string) DB::table('bill_allocations')->where('voucher_line_id', $line)->sum('amount'))->toBe('600.00');
});
