<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/*
 * Real concurrency for the books (A1), with separate PHP processes (each with its own database connection) acting at the same instant:
 *
 *  - An approved voucher is posted **once**: five processes posting it at once — one posts, four find it done, and the books hold one entry per line. The
 *    voucher's row lock and `posted_at` decide who posts; `unique(voucher_line_id)` on the books is the backstop.
 *  - A posted voucher has **one live reversal**: five processes reversing it at once — one makes the reversal, four are told one is already waiting. The
 *    original's row lock and the locking read decide; the unique key on the live reversal is the backstop.
 *
 * Commits to the test database (no wrapping transaction, which would hide the race) and cleans up after itself.
 */

/** @return list<string> */
function runVoucherWorkers(string $mode, array $args, int $count): array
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
        $running[] = [proc_open([PHP_BINARY, base_path('tests/Support/voucher_worker.php'), $mode, ...$args, $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env), $pipes];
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
    $this->company = makeCompany('VC'.$this->tag);
    $this->location = makeLocation($this->company, 'V'.$this->tag);
    $this->actor = makeUser([], [$this->company]);
    $c = $this->company->id;
    $now = now();

    foreach (['journal_voucher.view', 'journal_voucher.create', 'journal_voucher.edit'] as $permission) {
        $this->actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    // The smallest world a voucher needs, written straight to the tables: a group, two approved accounts, an open year.
    $group = DB::table('account_groups')->insertGetId(['company_id' => $c, 'code' => 'G'.$this->tag, 'name' => 'Group '.$this->tag, 'nature' => 'expense', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $ledger = fn (string $n) => DB::table('ledgers')->insertGetId([
        'company_id' => $c, 'code' => $n.$this->tag, 'name' => "Account {$n} {$this->tag}", 'ledger_type' => 'general', 'account_group_id' => $group,
        'approval_status' => 'approved', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $this->debitAccount = $ledger('D');
    $this->creditAccount = $ledger('C');
    $this->year = DB::table('financial_years')->insertGetId(['company_id' => $c, 'label' => 'R'.$this->tag, 'starts_on' => $now->copy()->subMonths(2)->toDateString(), 'ends_on' => $now->copy()->addMonths(2)->toDateString(), 'created_at' => $now, 'updated_at' => $now]);

    $this->voucher = function (bool $posted) use ($c, $now) {
        $id = DB::table('vouchers')->insertGetId([
            'company_id' => $c, 'location_id' => $this->location->id, 'voucher_type' => 'journal', 'voucher_number' => 'JV/'.$this->tag.'/'.Str::random(4),
            'voucher_date' => $now->toDateString(), 'financial_year_id' => $this->year, 'total_amount' => '750.00',
            'approval_status' => 'approved', 'approved_at' => $now, 'posted_at' => $posted ? $now : null, 'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach ([[1, $this->debitAccount, '750.00', '0.00'], [2, $this->creditAccount, '0.00', '750.00']] as [$no, $account, $dr, $cr]) {
            $line = DB::table('voucher_lines')->insertGetId(['company_id' => $c, 'voucher_id' => $id, 'line_no' => $no, 'ledger_id' => $account, 'debit' => $dr, 'credit' => $cr, 'created_at' => $now, 'updated_at' => $now]);

            if ($posted) {
                DB::table('ledger_entries')->insert(['company_id' => $c, 'location_id' => $this->location->id, 'financial_year_id' => $this->year, 'voucher_id' => $id, 'voucher_line_id' => $line,
                    'voucher_type' => 'journal', 'voucher_number' => 'JV', 'entry_date' => $now->toDateString(), 'ledger_id' => $account, 'debit' => $dr, 'credit' => $cr, 'created_at' => $now]);
            }
        }

        return $id;
    };
});

afterEach(function () {
    $id = $this->company->id;

    DB::table('ledger_entries')->where('company_id', $id)->delete();
    DB::table('voucher_lines')->where('company_id', $id)->delete();
    DB::table('vouchers')->where('company_id', $id)->update(['reversed_by_voucher_id' => null]);
    DB::table('vouchers')->where('company_id', $id)->whereNotNull('reverses_voucher_id')->delete();
    foreach (['vouchers', 'financial_years', 'ledgers', 'account_groups', 'activity_log', 'approvals', 'number_series', 'company_user'] as $table) {
        DB::table($table)->where('company_id', $id)->delete();
    }

    DB::table('model_has_permissions')->where('model_id', $this->actor->id)->where('model_type', 'user')->delete();
    DB::table('location_user')->where('user_id', $this->actor->id)->delete();
    User::query()->whereKey($this->actor->id)->update(['default_company_id' => null]);
    DB::table('locations')->where('company_id', $id)->delete();
    DB::table('companies')->where('id', $id)->delete();
    DB::table('users')->where('id', $this->actor->id)->delete();
});

it('posts an approved voucher once when several processes post it at the same moment', function () {
    $voucher = ($this->voucher)(false);

    $lines = runVoucherWorkers('post', [(string) $this->company->id, (string) $voucher], 5);

    $posted = collect($lines)->filter(fn (string $l) => $l === 'OK posted')->count();
    $idle = collect($lines)->filter(fn (string $l) => $l === 'OK nothing to do')->count();

    expect($posted)->toBe(1, implode(' | ', $lines))->and($idle)->toBe(4, implode(' | ', $lines))
        ->and(DB::table('ledger_entries')->where('voucher_id', $voucher)->count())->toBe(2)
        ->and(DB::table('vouchers')->where('id', $voucher)->value('posted_at'))->not->toBeNull();
});

it('makes one reversal of a posted voucher when several people reverse it at the same moment', function () {
    $voucher = ($this->voucher)(true);

    $lines = runVoucherWorkers('reverse', [(string) $this->company->id, (string) $this->actor->id, (string) $voucher], 5);

    $made = collect($lines)->filter(fn (string $l) => str_starts_with($l, 'OK '))->count();
    $told = collect($lines)->filter(fn (string $l) => str_starts_with($l, 'REFUSED:') && str_contains($l, 'already waiting'))->count();

    expect($made)->toBe(1, implode(' | ', $lines))->and($told)->toBe(4, implode(' | ', $lines))
        ->and(DB::table('vouchers')->where('reverses_voucher_id', $voucher)->count())->toBe(1);   // the refused ones gave their number back
});
