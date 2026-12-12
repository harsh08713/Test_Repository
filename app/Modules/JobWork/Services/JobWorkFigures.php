<?php

namespace App\Modules\JobWork\Services;

use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\Shared\Services\SettingsService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What has happened on a job work order, **worked out** from its entries and never stored. Per item sent:
 *
 *  - **sent** (quantity and the value that left stock), **returned** unused, **wasted** (lost at the job worker and written off);
 *  - **consumed** = processed units received (good + rejected) × the line's `per_output`, but never more than what was sent and not returned or wasted (a job worker who used less is not
 *    charged more material than they had);
 *  - **with the job worker** = sent − returned − wasted − consumed, never below zero, valued at the line's average sending cost.
 *
 * For the order: good and rejected units, the job charges, how many more processed units the material that is out can still make (with the company's tolerance), the first day material left,
 * and the day it is due back by (`job_work.return_days` after that, 365 by default: the GST rule for inputs sent for job work). Screens, the service and the reports read only this.
 */
final class JobWorkFigures
{
    public function __construct(private readonly SettingsService $settings) {}

    public function tolerancePercent(int $companyId): int
    {
        return max(0, (int) $this->settings->get('job_work.tolerance_percent', $companyId));
    }

    public function returnDays(int $companyId): int
    {
        return max(1, (int) $this->settings->get('job_work.return_days', $companyId));
    }

    /**
     * @return array{
     *     lines: list<array{id: int, line_no: int, item_id: int, item_name: string, planned: string, per_output: string, sent: string, sent_value: string, average_cost: string|null, returned: string,
     *         returned_value: string, wasted: string, wasted_value: string, consumed: string, consumed_value: string, with_worker: string, with_worker_value: string, may_send: string, batches: list<int>}>,
     *     expected: string, good: string, rejected: string, still_expected: string, may_receive: string, charges: string, received_value: string,
     *     with_worker_value: string, first_sent_at: string|null, due_back_by: string|null, days_out: int|null, overdue: bool, accounted: bool
     * }
     */
    public function forOrder(JobWorkOrder $order, ?CarbonInterface $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $tolerance = bcadd('1', bcdiv((string) $this->tolerancePercent((int) $order->company_id), '100', 6), 6);

        $receipts = DB::table('job_work_entries')->where('job_work_order_id', $order->id)->where('kind', 'receipt')
            ->selectRaw('coalesce(sum(good_quantity), 0) as good, coalesce(sum(rejected_quantity), 0) as rejected, coalesce(sum(charge_amount), 0) as charges, coalesce(sum(good_quantity * unit_cost), 0) as received_value')
            ->first();
        $good = bcadd((string) ($receipts->good ?? '0'), '0', 3);
        $rejected = bcadd((string) ($receipts->rejected ?? '0'), '0', 3);
        $made = bcadd($good, $rejected, 3);

        $moves = [];

        foreach (DB::table('job_work_entry_lines as l')->join('job_work_entries as e', 'e.id', '=', 'l.job_work_entry_id')->where('e.job_work_order_id', $order->id)
            ->groupBy('l.job_work_line_id', 'l.movement')->selectRaw('l.job_work_line_id as line, l.movement, sum(l.quantity) as quantity, sum(l.value) as value')->get() as $row) {
            $moves[(int) $row->line][(string) $row->movement] = ['quantity' => bcadd((string) $row->quantity, '0', 3), 'value' => bcadd((string) $row->value, '0', 2)];
        }

        $batches = [];

        foreach (DB::table('job_work_entry_lines as l')->join('job_work_entries as e', 'e.id', '=', 'l.job_work_entry_id')->where('e.job_work_order_id', $order->id)
            ->where('l.movement', 'sent')->whereNotNull('l.batch_id')->distinct()->get(['l.job_work_line_id', 'l.batch_id']) as $row) {
            $batches[(int) $row->job_work_line_id][] = (int) $row->batch_id;
        }

        $lines = [];
        $capacity = null;   // how many processed units the material that is out can make in all, by its scarcest input
        $withWorkerValue = '0.00';

        foreach ($order->lines()->get() as $line) {
            $m = $moves[(int) $line->id] ?? [];
            $sent = $m['sent']['quantity'] ?? '0.000';
            $sentValue = $m['sent']['value'] ?? '0.00';
            $returned = $m['returned']['quantity'] ?? '0.000';
            $wasted = $m['wasted']['quantity'] ?? '0.000';
            $out = $this->floor0(bcsub(bcsub($sent, $returned, 3), $wasted, 3));
            $wanted = bcadd(bcmul($made, (string) $line->per_output, 8), '0.0005', 3);
            $consumed = bccomp($wanted, $out, 3) < 0 ? $wanted : $out;
            $withWorker = $this->floor0(bcsub($out, $consumed, 3));
            $average = bccomp($sent, '0', 3) > 0 ? bcdiv($sentValue, $sent, 8) : null;
            $value = $average === null ? '0.00' : bcadd(bcmul($withWorker, $average, 6), '0.005', 2);
            $withWorkerValue = bcadd($withWorkerValue, $value, 2);

            $lineCapacity = bcdiv(bcadd(bcsub($out, '0', 3), '0', 3), (string) $line->per_output, 3);   // units this input supports, counting what is already made
            $capacity = $capacity === null || bccomp($lineCapacity, $capacity, 3) < 0 ? $lineCapacity : $capacity;

            $lines[] = [
                'id' => (int) $line->id, 'line_no' => (int) $line->line_no, 'item_id' => (int) $line->item_id, 'item_name' => (string) $line->item_name,
                'planned' => bcadd((string) $line->planned_quantity, '0', 3), 'per_output' => (string) $line->per_output,
                'sent' => $sent, 'sent_value' => $sentValue, 'average_cost' => $average === null ? null : bcadd($average, '0.00005', 4),
                'returned' => $returned, 'returned_value' => $m['returned']['value'] ?? '0.00', 'wasted' => $wasted, 'wasted_value' => $m['wasted']['value'] ?? '0.00',
                'consumed' => $consumed, 'consumed_value' => $average === null ? '0.00' : bcadd(bcmul($consumed, $average, 6), '0.005', 2),
                'with_worker' => $withWorker, 'with_worker_value' => $value,
                'may_send' => $this->floor0(bcsub(bcmul((string) $line->planned_quantity, $tolerance, 3), $sent, 3)),
                'batches' => array_values(array_unique($batches[(int) $line->id] ?? [])),
            ];
        }

        $expected = bcadd((string) $order->expected_quantity, '0', 3);
        $mayReceive = $capacity === null ? '0.000' : $this->floor0(bcsub(bcmul($capacity, $tolerance, 3), $made, 3));
        $firstSent = DB::table('job_work_entries')->where('job_work_order_id', $order->id)->where('kind', 'dispatch')->min('recorded_at');
        $firstSentAt = $firstSent === null ? null : Carbon::parse((string) $firstSent);
        $dueBack = $firstSentAt?->copy()->startOfDay()->addDays($this->returnDays((int) $order->company_id));
        $accounted = collect($lines)->every(fn (array $l): bool => bccomp($l['with_worker'], '0', 3) === 0);

        return [
            'lines' => $lines, 'expected' => $expected, 'good' => $good, 'rejected' => $rejected,
            'still_expected' => $this->floor0(bcsub($expected, $made, 3)), 'may_receive' => $mayReceive,
            'charges' => bcadd((string) ($receipts->charges ?? '0'), '0', 2), 'received_value' => bcadd((string) ($receipts->received_value ?? '0'), '0.005', 2),
            'with_worker_value' => $withWorkerValue,
            'first_sent_at' => $firstSentAt?->toDateString(), 'due_back_by' => $dueBack?->toDateString(),
            'days_out' => $firstSentAt === null ? null : (int) $firstSentAt->copy()->startOfDay()->diffInDays($today, false),
            'overdue' => $dueBack !== null && ! $accounted && $dueBack->lessThan($today),
            'accounted' => $accounted,
        ];
    }

    private function floor0(string $value): string
    {
        return bccomp($value, '0', 3) > 0 ? bcadd($value, '0', 3) : '0.000';
    }
}
