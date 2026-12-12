<?php

namespace App\Modules\JobWork\Services;

use App\Modules\JobWork\Models\JobWorkEntry;
use App\Modules\JobWork\Models\JobWorkLine;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\Masters\Models\State;
use App\Modules\Sales\Services\Gst\GstUnitCodes;
use App\Modules\Shared\Support\FinancialYear;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The working for **GST ITC-04** (rule 45(3) of the CGST Rules): what a principal sent to job workers and what came back, for a period, from the job work
 * records (`job_work_entries`) — **read-only**, it changes nothing. It is the figures the form asks for, laid out as its tables; it is **not the portal's
 * upload file** (that is made by the GST offline tool) and it has not been checked against that tool.
 *
 *  - **Table 4** — every challan line that left in the period: job worker (GSTIN, else state), challan number and date, inputs, the item, its HSN and UQC, the
 *    quantity, the taxable value (what the material cost when it was sent) and the tax rates that would apply (IGST to another state, CGST + SGST within it).
 *  - **Table 5A** — what came back in the period, **against the original challans**: the quantity of each input received back — used in the processed units
 *    received, or returned unused — and what was lost (written off), with the job worker's own document and the nature of the work. The job work records know
 *    how much of each input an order has used, not which challan it came out of, so the oldest material is taken to have come back first (**first in, first
 *    out**, challan by challan); the quantities used are `JobWorkFigures`' own (processed units × the input per unit, never more than was out).
 *  - **Still out past the time allowed** (`job_work.return_days`, a year for inputs): GST treats such inputs as supplied to the job worker on the day the time ran
 *    out (section 143(3)), so they are listed apart — tax is due on them.
 *  - Tables **5B** (from one job worker to another) and **5C** (sold from the job worker's premises) stay empty: the system cannot record either.
 *
 * Orders are read through the person's own reach (the branch scope of `JobWorkOrder`).
 */
final class Itc04Statement
{
    public function __construct(private readonly JobWorkFigures $figures) {}

    /**
     * The filing periods to offer: the half-years and whole years of this financial year and the one before. Since October 2021 a principal with a turnover
     * above ₹5 crore files half-yearly (April–September by 25 October, October–March by 25 April); others file yearly by 25 April.
     *
     * @return array<string, array{label: string, from: string, to: string}>
     */
    public function periods(?CarbonInterface $today = null): array
    {
        $today = ($today ?? now())->copy();
        $start = FinancialYear::startYear($today);
        $out = [];

        foreach ([$start, $start - 1] as $year) {
            $fy = $year.'-'.substr((string) ($year + 1), -2);
            $out["{$year}-H2"] = ['label' => "October–March {$fy}", 'from' => ($year).'-10-01', 'to' => ($year + 1).'-03-31'];
            $out["{$year}-H1"] = ['label' => "April–September {$fy}", 'from' => "{$year}-04-01", 'to' => "{$year}-09-30"];
            $out["{$year}-FY"] = ['label' => "Whole year {$fy}", 'from' => "{$year}-04-01", 'to' => ($year + 1).'-03-31'];
        }

        return $out;
    }

    /**
     * @return array{
     *     sent: list<array<string, string|null>>, received: list<array<string, string|null>>, overdue: list<array<string, string|null>>,
     *     problems: list<string>, totals: array{sent_value: string, sent_lines: int, received_lines: int, overdue_value: string}
     * }
     */
    public function build(string $from, string $to, ?int $branchId = null): array
    {
        $end = Carbon::parse($to)->endOfDay();
        $start = Carbon::parse($from)->startOfDay();
        $sent = $received = $overdue = [];
        $problems = [];
        $stateNames = State::query()->pluck('name', 'gst_code')->map(fn ($n) => (string) $n)->all();

        $orders = JobWorkOrder::query()
            ->with(['location:id,name,state_code', 'supplier:id,name,gstin', 'lines.item:id,code,name,hsn_code,gst_rate,base_unit_id', 'lines.item.baseUnit:id,code'])
            ->when($branchId !== null, fn ($q) => $q->where('location_id', $branchId))
            ->whereHas('entries', fn ($q) => $q->where('recorded_at', '<=', $end))
            ->orderBy('order_number')->orderBy('id')->get();

        foreach ($orders as $order) {
            $worker = $this->worker($order, $stateNames, $problems);
            $branchState = (string) ($order->location->state_code ?? '');

            if ($branchState === '') {
                $problems[] = "Branch {$order->location?->name} has no state: the tax rates of order {$order->order_number} cannot be split into IGST or CGST + SGST.";
            }

            $lines = $order->lines->keyBy('id');
            $returnDays = $this->figures->returnDays((int) $order->company_id);

            // per input: the challan lots still out (oldest first), and what has been sent, returned, lost and used so far
            $lots = $tally = [];

            foreach ($lines as $id => $line) {
                $lots[$id] = [];
                $tally[$id] = ['sent' => '0.000', 'returned' => '0.000', 'wasted' => '0.000', 'consumed' => '0.000'];
            }

            $made = '0.000';
            $entries = JobWorkEntry::query()->where('job_work_order_id', $order->id)->where('recorded_at', '<=', $end)->with('movements')->orderBy('recorded_at')->orderBy('id')->get();

            foreach ($entries as $entry) {
                $inPeriod = $entry->recorded_at->greaterThanOrEqualTo($start);

                if ($entry->kind === 'dispatch') {
                    foreach ($entry->movements->where('movement', 'sent') as $move) {
                        $line = $lines->get($move->job_work_line_id);

                        if (! $line instanceof JobWorkLine) {
                            continue;
                        }

                        $quantity = bcadd((string) $move->quantity, '0', 3);
                        $lots[$line->id][] = ['challan' => (string) $entry->challan_no, 'date' => $entry->recorded_at->toDateString(), 'left' => $quantity,
                            'unit_value' => bccomp($quantity, '0', 3) > 0 ? bcdiv((string) $move->value, $quantity, 8) : '0'];
                        $tally[$line->id]['sent'] = bcadd($tally[$line->id]['sent'], $quantity, 3);

                        if ($inPeriod) {
                            $sent[] = [...$worker, ...$this->rates($line, $branchState, $worker['state_code'] ?? ''),
                                'order_number' => $order->order_number, 'branch' => $order->location?->name, 'challan_no' => $entry->challan_no, 'challan_date' => $entry->recorded_at->toDateString(),
                                'goods_type' => 'Inputs', 'item_name' => $line->item_name, 'hsn' => $line->item?->hsn_code, 'uqc' => $this->uqc($line, $problems),
                                'quantity' => $quantity, 'taxable_value' => bcadd((string) $move->value, '0', 2)];
                        }
                    }

                    continue;
                }

                // a receipt: processed units came back (each used material of every input), unused material came back, some was lost
                $made = bcadd($made, bcadd((string) $entry->good_quantity, (string) $entry->rejected_quantity, 3), 3);
                $processed = bcadd(bcadd((string) $entry->good_quantity, (string) $entry->rejected_quantity, 3), '0', 3);

                foreach ($lines as $id => $line) {
                    $moves = $entry->movements->where('job_work_line_id', $id);
                    $returned = $this->sum($moves->where('movement', 'returned')->pluck('quantity')->all());
                    $wasted = $this->sum($moves->where('movement', 'wasted')->pluck('quantity')->all());

                    $tally[$id]['returned'] = bcadd($tally[$id]['returned'], $returned, 3);
                    $tally[$id]['wasted'] = bcadd($tally[$id]['wasted'], $wasted, 3);
                    $out = $this->floor0(bcsub(bcsub($tally[$id]['sent'], $tally[$id]['returned'], 3), $tally[$id]['wasted'], 3));
                    $wanted = bcadd(bcmul($made, (string) $line->per_output, 8), '0.0005', 3);       // as JobWorkFigures works it out
                    $usedSoFar = bccomp($wanted, $out, 3) < 0 ? $wanted : $out;
                    $used = $this->floor0(bcsub($usedSoFar, $tally[$id]['consumed'], 3));
                    $tally[$id]['consumed'] = bcadd($tally[$id]['consumed'], $used, 3);

                    if (bccomp(bcadd(bcadd($used, $returned, 3), $wasted, 3), '0', 3) === 0) {
                        continue;
                    }

                    $pieces = [];

                    foreach (['used' => $used, 'unused' => $returned, 'lost' => $wasted] as $kind => $quantity) {
                        foreach ($this->take($lots[$id], $quantity) as [$challan, $date, $q]) {
                            $key = $challan.'|'.$date;
                            $pieces[$key] ??= ['challan' => $challan, 'date' => $date, 'used' => '0.000', 'unused' => '0.000', 'lost' => '0.000'];
                            $pieces[$key][$kind] = bcadd($pieces[$key][$kind], $q, 3);
                        }
                    }

                    if (! $inPeriod) {
                        continue;
                    }

                    foreach ($pieces as $p) {
                        $back = bcadd($p['used'], $p['unused'], 3);
                        $uqc = $this->uqc($line, $problems);
                        $received[] = [...$worker,
                            'order_number' => $order->order_number, 'branch' => $order->location?->name, 'worker_document_no' => $entry->document_no, 'received_date' => $entry->recorded_at->toDateString(),
                            'item_name' => $line->item_name, 'uqc' => $uqc, 'quantity' => $back, 'used' => $p['used'], 'unused' => $p['unused'],
                            'received_as' => $this->receivedAs($p['used'], $p['unused'], $processed, $order),
                            'original_challan_no' => $p['challan'] === '' ? null : $p['challan'], 'original_challan_date' => $p['date'] === '' ? null : $p['date'],
                            'nature' => $order->process, 'loss_uqc' => bccomp($p['lost'], '0', 3) > 0 ? $uqc : null, 'loss_quantity' => bccomp($p['lost'], '0', 3) > 0 ? $p['lost'] : null];

                        if ($p['challan'] === '') {
                            $problems[] = "Order {$order->order_number}: more of {$line->item_name} is shown as back than was sent; check its entries.";
                        }
                    }
                }
            }

            // what is still out at the end of the period, past the time allowed
            foreach ($lots as $id => $queue) {
                $line = $lines->get($id);

                foreach ($queue as $lot) {
                    if (! $line instanceof JobWorkLine || bccomp($lot['left'], '0', 3) <= 0 || $lot['challan'] === '') {
                        continue;
                    }

                    $due = Carbon::parse($lot['date'])->addDays($returnDays);

                    if ($due->greaterThan($end)) {
                        continue;
                    }

                    $overdue[] = [...$worker, 'order_number' => $order->order_number, 'branch' => $order->location?->name, 'challan_no' => $lot['challan'], 'challan_date' => $lot['date'],
                        'item_name' => $line->item_name, 'uqc' => $this->uqc($line, $problems), 'quantity' => $lot['left'],
                        'value' => bcadd(bcmul($lot['left'], $lot['unit_value'], 6), '0.005', 2), 'due_back_by' => $due->toDateString()];
                }
            }
        }

        $sum = fn (array $rows, string $key): string => array_reduce($rows, fn (string $c, array $r): string => bcadd($c, (string) ($r[$key] ?? '0'), 2), '0.00');

        return [
            'sent' => $sent, 'received' => $received, 'overdue' => $overdue, 'problems' => array_values(array_unique($problems)),
            'totals' => ['sent_value' => $sum($sent, 'taxable_value'), 'sent_lines' => count($sent), 'received_lines' => count($received), 'overdue_value' => $sum($overdue, 'value')],
        ];
    }

    // ---- inside ---------------------------------------------------------------------------------------------------------------------------------

    /**
     * The job worker as the form names them: the GSTIN, or — for one who is not registered — the state.
     *
     * @param  array<string, string>  $stateNames
     * @param  list<string>  $problems
     * @return array{worker: string, worker_gstin: string|null, worker_state: string|null, state_code: string|null}
     */
    private function worker(JobWorkOrder $order, array $stateNames, array &$problems): array
    {
        $gstin = strtoupper(trim((string) ($order->supplier->gstin ?? '')));
        $code = $gstin !== '' ? substr($gstin, 0, 2) : null;

        if ($code === null) {
            $code = DB::table('ledger_addresses')->join('states', 'states.id', '=', 'ledger_addresses.state_id')
                ->where('ledger_addresses.ledger_id', $order->supplier_ledger_id)->whereNull('ledger_addresses.deleted_at')
                ->orderByDesc('ledger_addresses.is_default_billing')->orderBy('ledger_addresses.id')->value('states.gst_code');
            $code = $code === null ? null : (string) $code;
        }

        if ($gstin === '' && $code === null) {
            $problems[] = "Job worker {$order->supplier_name} has neither a GSTIN nor an address with a state: the form needs one of them.";
        }

        return [
            'worker' => $order->supplier_name, 'worker_gstin' => $gstin === '' ? null : $gstin,
            'worker_state' => $code === null ? null : $code.'-'.($stateNames[$code] ?? ''), 'state_code' => $code,
        ];
    }

    /** @return array{igst_rate: string|null, cgst_rate: string|null, sgst_rate: string|null} */
    private function rates(JobWorkLine $line, string $branchState, string $workerState): array
    {
        $rate = $line->item?->gst_rate === null ? null : $this->trim((string) $line->item->gst_rate);

        if ($rate === null || $branchState === '' || $workerState === '') {
            return ['igst_rate' => null, 'cgst_rate' => null, 'sgst_rate' => null];
        }

        return $branchState === $workerState
            ? ['igst_rate' => null, 'cgst_rate' => $this->trim(bcdiv($rate, '2', 3)), 'sgst_rate' => $this->trim(bcdiv($rate, '2', 3))]
            : ['igst_rate' => $rate, 'cgst_rate' => null, 'sgst_rate' => null];
    }

    /** @param  list<string>  $problems */
    private function uqc(JobWorkLine $line, array &$problems): string
    {
        $unit = (string) ($line->item->baseUnit->code ?? '');
        $uqc = GstUnitCodes::for($unit);

        if ($uqc === 'OTH') {
            $problems[] = "The unit “{$unit}” of {$line->item_name} has no GST unit code, so it is shown as OTH (others).";
        }

        return $uqc;
    }

    /**
     * Take a quantity from the oldest lots first; whatever there is no lot for comes back with an empty challan (a sign that the records disagree).
     *
     * @param  list<array{challan: string, date: string, left: string, unit_value: string}>  $lots
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function take(array &$lots, string $quantity): array
    {
        $taken = [];
        $need = $quantity;

        foreach ($lots as &$lot) {
            if (bccomp($need, '0', 3) <= 0) {
                break;
            }

            if (bccomp($lot['left'], '0', 3) <= 0) {
                continue;
            }

            $q = bccomp($lot['left'], $need, 3) < 0 ? $lot['left'] : $need;
            $lot['left'] = bcsub($lot['left'], $q, 3);
            $need = bcsub($need, $q, 3);
            $taken[] = [$lot['challan'], $lot['date'], $q];
        }
        unset($lot);

        if (bccomp($need, '0', 3) > 0) {
            $taken[] = ['', '', $need];
        }

        return $taken;
    }

    private function receivedAs(string $used, string $unused, string $processed, JobWorkOrder $order): string
    {
        $parts = [];

        if (bccomp($used, '0', 3) > 0) {
            $parts[] = 'used in '.$this->trim($processed).' '.$order->output_item_name.' received';
        }

        if (bccomp($unused, '0', 3) > 0) {
            $parts[] = 'returned unused';
        }

        return $parts === [] ? 'lost at the job worker' : ucfirst(implode('; ', $parts));
    }

    /** @param  list<mixed>  $values */
    private function sum(array $values): string
    {
        return array_reduce($values, fn (string $c, mixed $v): string => bcadd($c, (string) $v, 3), '0.000');
    }

    private function floor0(string $value): string
    {
        return bccomp($value, '0', 3) > 0 ? bcadd($value, '0', 3) : '0.000';
    }

    private function trim(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
