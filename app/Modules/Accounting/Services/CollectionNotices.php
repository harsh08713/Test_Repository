<?php

namespace App\Modules\Accounting\Services;

use App\Models\User;
use App\Modules\Accounting\Notifications\BillsOverdueNotification;
use App\Modules\Shared\Support\Format;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells each salesperson, once per bill, when invoices of their customers fall due unpaid (A2) — a digest per person, in the app. A bill is **claimed** by a
 * conditional update of `overdue_notified_at` before anyone is told, so overlapping runs tell nobody twice; a bill paid before it fell due is claimed and told
 * to nobody. A failed notice is logged and never undoes the claim (the person can still see the bill on the outstanding page).
 */
final class CollectionNotices
{
    public function __construct(private readonly Outstanding $figures) {}

    /** @return int the people told */
    public function run(?Carbon $now = null): int
    {
        $now ??= now();
        $today = $now->toDateString();
        $told = 0;

        $candidates = DB::table('bills')->where('side', 'receivable')->whereNull('cancelled_at')->whereNull('overdue_notified_at')
            ->whereNotNull('salesperson_id')->where('due_date', '<', $today)->orderBy('id')->limit(5000)
            ->get(['id', 'salesperson_id', 'ledger_id', 'bill_number']);

        if ($candidates->isEmpty()) {
            return 0;
        }

        $due = $this->figures->dueNow($candidates->pluck('id')->map(fn ($id) => (int) $id)->all(), false);
        $names = DB::table('ledgers')->whereIn('id', $candidates->pluck('ledger_id')->unique()->all())->pluck('name', 'id');
        $digest = [];

        foreach ($candidates as $bill) {
            $claimed = DB::table('bills')->where('id', $bill->id)->whereNull('overdue_notified_at')->update(['overdue_notified_at' => $now]) === 1;

            if ($claimed && bccomp($due[(int) $bill->id] ?? '0', '0', 2) > 0) {
                $digest[(int) $bill->salesperson_id][] = ['line' => "{$bill->bill_number} – ".($names[$bill->ledger_id] ?? '').' – '.Format::inr($due[(int) $bill->id]), 'due' => $due[(int) $bill->id]];
            }
        }

        foreach ($digest as $userId => $bills) {
            $user = User::query()->whereKey($userId)->where('is_active', true)->first();

            if ($user === null) {
                continue;
            }

            try {
                $total = array_reduce($bills, fn (string $c, array $b) => bcadd($c, $b['due'], 2), '0.00');
                $url = $user->can('outstanding.view') ? route('accounts.outstanding.index', ['person' => $userId], false) : route('sales.invoices.index', [], false);
                $user->notify(new BillsOverdueNotification(count($bills), Format::inr($total), array_slice(array_column($bills, 'line'), 0, 5), $url));
                $told++;
            } catch (Throwable $e) {
                Log::warning('An overdue-invoice notice could not be sent.', ['user' => $userId, 'error' => $e->getMessage()]);
            }
        }

        return $told;
    }
}
