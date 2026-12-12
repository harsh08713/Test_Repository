<?php

namespace App\Modules\Procurement\Services;

use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Services\CostResolver;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Models\RfqItem;
use App\Modules\Procurement\Models\RfqQuoteLine;
use App\Modules\Procurement\Models\RfqSupplier;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The comparison of a request's quotations — the one place it is worked out (the request's page, the award and the demo read it; the award stores its outcome on the
 * line). Read-only.
 *
 * * A quotation is **valid** when the supplier has quoted and its valid-until date has not passed (as of the day asked). An expired or withdrawn quotation is shown
 *   but cannot be chosen and is never the lowest.
 * * Per line: each supplier's rate (per unit of the line, before GST), the amount (quantity × rate, half up to the paisa), its lead time and the date it would
 *   arrive if ordered that day; the **lowest valid rate** (ties: every supplier at it is lowest) and how far above it each other valid price is (%).
 * * Context, beside the prices and never instead of them: the supplier's vendor grade over the last 365 days (VendorPerformance), the item's cost on our books
 *   (CostResolver, per unit of the line) and the last rate it was ordered at (approved, uncancelled orders the person can see, same unit).
 *
 * Money and quantities are strings (bcmath).
 */
final class RfqComparison
{
    public function __construct(
        private readonly VendorPerformance $vendors,
        private readonly CostResolver $costs,
    ) {}

    /**
     * @return array{
     *     suppliers: array<int, array{id: int, supplier_ledger_id: int, name: string, state: string, quote_reference: string|null, quote_date: string|null, valid_until: string|null, expired: bool, valid: bool, late: bool, payment_terms: string|null, remarks: string|null, decline_reason: string|null, total: string, lines_quoted: int, lowest_lines: int, grade: string|null, score: string|null, purchase_order_id: int|null}>,
     *     lines: array<int, array{id: int, line_no: int, item_id: int, item_name: string, quantity: string, unit_id: int, unit_code: string, needed_by: string|null, quotes: array<int, array{rate: string, amount: string, lead_time_days: int|null, arrives: string|null, late: bool, remarks: string|null, valid: bool, lowest: bool, above_percent: string|null}>, lowest_rate: string|null, lowest_amount: string|null, lowest_suppliers: list<int>, book_rate: string|null, last_rate: string|null, awarded_rfq_supplier_id: int|null, awarded_rate: string|null, award_reason: string|null}>,
     *     lowest_total: string, lines_with_quote: int, lines_without_quote: int
     * }
     */
    public function compare(Rfq $rfq, ?CarbonInterface $today = null, bool $withContext = true): array
    {
        $day = Carbon::instance(($today ?? now())->copy()->startOfDay());
        $neededBy = $rfq->needed_by?->toDateString();

        $suppliers = RfqSupplier::query()->where('rfq_id', $rfq->getKey())->orderBy('id')->get();
        $items = RfqItem::query()->with('unit:id,code')->where('rfq_id', $rfq->getKey())->orderBy('line_no')->get();
        $quotes = RfqQuoteLine::query()->whereIn('rfq_supplier_id', $suppliers->modelKeys())->get()->groupBy('rfq_item_id');

        $grades = [];

        if ($withContext && $suppliers->isNotEmpty()) {
            foreach ($this->vendors->forPeriod($day->copy()->subDays(365)->toDateString(), $day->toDateString(), (int) $rfq->location_id, $day) as $row) {
                $grades[(int) $row['supplier_id']] = ['grade' => (string) $row['grade'], 'score' => $row['score'] === null ? null : (string) $row['score']];
            }
        }

        $out = ['suppliers' => [], 'lines' => [], 'lowest_total' => '0.00', 'lines_with_quote' => 0, 'lines_without_quote' => 0];

        foreach ($suppliers as $s) {
            $expired = $s->hasExpired($day);
            $out['suppliers'][(int) $s->id] = [
                'id' => (int) $s->id, 'supplier_ledger_id' => (int) $s->supplier_ledger_id, 'name' => $s->supplier_name, 'state' => $s->state,
                'quote_reference' => $s->quote_reference, 'quote_date' => $s->quote_date?->toDateString(), 'valid_until' => $s->valid_until?->toDateString(),
                'expired' => $expired, 'valid' => $s->state === 'quoted' && ! $expired,
                'late' => $s->recorded_at !== null && $s->recorded_at->toDateString() > $rfq->reply_by->toDateString(),
                'payment_terms' => $s->payment_terms, 'remarks' => $s->remarks, 'decline_reason' => $s->decline_reason,
                'total' => '0.00', 'lines_quoted' => 0, 'lowest_lines' => 0,
                'grade' => $grades[(int) $s->supplier_ledger_id]['grade'] ?? ($withContext ? VendorPerformance::NOT_RATED : null),
                'score' => $grades[(int) $s->supplier_ledger_id]['score'] ?? null,
                'purchase_order_id' => $s->purchase_order_id === null ? null : (int) $s->purchase_order_id,
            ];
        }

        $books = $withContext ? Item::query()->whereIn('id', $items->pluck('item_id')->all())->get()->keyBy('id') : collect();

        foreach ($items as $line) {
            $row = [
                'id' => (int) $line->id, 'line_no' => (int) $line->line_no, 'item_id' => (int) $line->item_id, 'item_name' => $line->item_name,
                'quantity' => (string) $line->quantity, 'unit_id' => (int) $line->unit_id, 'unit_code' => (string) $line->unit?->code, 'needed_by' => $neededBy,
                'quotes' => [], 'lowest_rate' => null, 'lowest_amount' => null, 'lowest_suppliers' => [], 'book_rate' => null, 'last_rate' => null,
                'awarded_rfq_supplier_id' => $line->awarded_rfq_supplier_id === null ? null : (int) $line->awarded_rfq_supplier_id,
                'awarded_rate' => $line->awarded_rate === null ? null : (string) $line->awarded_rate, 'award_reason' => $line->award_reason,
            ];

            foreach ($quotes->get($line->id, collect()) as $q) {
                $supplier = $out['suppliers'][(int) $q->rfq_supplier_id] ?? null;

                if ($supplier === null || $supplier['state'] !== 'quoted') {
                    continue;   // a declined supplier's old prices are not shown
                }

                $rate = bcadd((string) $q->rate, '0', 4);
                $arrives = $q->lead_time_days === null ? null : $day->copy()->addDays((int) $q->lead_time_days)->toDateString();
                $row['quotes'][(int) $q->rfq_supplier_id] = [
                    'rate' => $rate, 'amount' => self::amount((string) $line->quantity, $rate), 'lead_time_days' => $q->lead_time_days === null ? null : (int) $q->lead_time_days,
                    'arrives' => $arrives, 'late' => $arrives !== null && $neededBy !== null && $arrives > $neededBy, 'remarks' => $q->remarks,
                    'valid' => $supplier['valid'], 'lowest' => false, 'above_percent' => null,
                ];
                $out['suppliers'][(int) $q->rfq_supplier_id]['total'] = bcadd($out['suppliers'][(int) $q->rfq_supplier_id]['total'], $row['quotes'][(int) $q->rfq_supplier_id]['amount'], 2);
                $out['suppliers'][(int) $q->rfq_supplier_id]['lines_quoted']++;

                if ($supplier['valid'] && ($row['lowest_rate'] === null || bccomp($rate, $row['lowest_rate'], 4) < 0)) {
                    $row['lowest_rate'] = $rate;
                }
            }

            if ($row['lowest_rate'] !== null) {
                foreach ($row['quotes'] as $sid => $q) {
                    if (! $q['valid']) {
                        continue;
                    }

                    if (bccomp($q['rate'], $row['lowest_rate'], 4) === 0) {
                        $row['quotes'][$sid]['lowest'] = true;
                        $row['lowest_suppliers'][] = $sid;
                        $out['suppliers'][$sid]['lowest_lines']++;
                    } elseif (bccomp($row['lowest_rate'], '0', 4) > 0) {
                        $row['quotes'][$sid]['above_percent'] = self::round1(bcdiv(bcmul(bcsub($q['rate'], $row['lowest_rate'], 4), '100', 6), $row['lowest_rate'], 6));
                    }
                }

                $row['lowest_amount'] = self::amount($row['quantity'], $row['lowest_rate']);
                $out['lowest_total'] = bcadd($out['lowest_total'], $row['lowest_amount'], 2);
                $out['lines_with_quote']++;
            } else {
                $out['lines_without_quote']++;
            }

            if ($withContext) {
                $item = $books->get($line->item_id);
                $unit = $line->unit()->first();
                $book = $item !== null && $unit !== null ? $this->costs->unitCost($item, $unit, (int) $rfq->location_id) : null;
                $row['book_rate'] = $book['unit_cost'] ?? null;
                $last = PurchaseOrder::query()->join('purchase_order_items as i', 'i.purchase_order_id', '=', 'purchase_orders.id')
                    ->where('purchase_orders.approval_status', 'approved')->where('purchase_orders.state', '<>', 'cancelled')->whereNull('i.deleted_at')
                    ->where('i.item_id', $line->item_id)->where('i.unit_id', $line->unit_id)
                    ->orderByDesc('purchase_orders.po_date')->orderByDesc('purchase_orders.id')->value('i.rate');
                $row['last_rate'] = $last === null ? null : bcadd((string) $last, '0', 4);
            }

            $out['lines'][(int) $line->id] = $row;
        }

        return $out;
    }

    /** Quantity × rate, half up to the paisa — the same rounding a purchase order line uses. */
    public static function amount(string $quantity, string $rate): string
    {
        return bcadd(bcmul($quantity, $rate, 7), '0.005', 2);
    }

    private static function round1(string $value): string
    {
        return bcadd($value, bccomp($value, '0', 6) < 0 ? '-0.05' : '0.05', 1);
    }
}
