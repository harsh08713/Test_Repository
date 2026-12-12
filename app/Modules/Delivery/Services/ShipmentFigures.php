<?php

namespace App\Modules\Delivery\Services;

use App\Modules\Delivery\Models\Shipment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one place delivery figures are worked out (FORMULAS.md `shipment.*`). Read-only.
 *
 *  - **Time to deliver** = delivered − dispatched, in hours (to one decimal) and as "2 days 4 hours". Only a delivered shipment that was dispatched has one.
 *  - **On time** = delivered on or before the date it was promised by (the date, not the hour: a promise is a day).
 *  - **Late** = still on its way after the promised date (Shipment::scopeLate); **days late** counts from the day after the promise.
 *  - **Per carrier** (shipments dispatched in a period, from a query the caller has already restricted): how many, delivered, on time and its share of the delivered,
 *    the average time to deliver, failed attempts, returned, lost, and the freight paid where it was entered.
 */
final class ShipmentFigures
{
    /** Hours from dispatch to delivery, for the shipments table aliased `shipments` — the SQL twin of `hours()`. */
    public const HOURS_SQL = 'TIMESTAMPDIFF(MINUTE, shipments.dispatched_at, shipments.delivered_at) / 60';

    /** 1 when delivered on or before the promised date, 0 when delivered after it, null when not delivered. */
    public const ON_TIME_SQL = "CASE WHEN shipments.status <> 'delivered' THEN NULL WHEN DATE(shipments.delivered_at) <= shipments.promised_by THEN 1 ELSE 0 END";

    /** Hours from dispatch to delivery (one decimal), or null. */
    public function hours(Shipment $shipment): ?string
    {
        if ($shipment->status !== 'delivered' || $shipment->dispatched_at === null || $shipment->delivered_at === null) {
            return null;
        }

        $minutes = max(0, (int) floor(($shipment->delivered_at->getTimestamp() - $shipment->dispatched_at->getTimestamp()) / 60));

        return bcadd(bcdiv((string) $minutes, '60', 2), '0.05', 1);
    }

    /** "2 days 4 hours", "5 hours", "40 minutes" — the time to deliver in words, or null. */
    public function took(Shipment $shipment): ?string
    {
        if ($this->hours($shipment) === null) {
            return null;
        }

        $minutes = max(0, (int) floor(($shipment->delivered_at->getTimestamp() - $shipment->dispatched_at->getTimestamp()) / 60));
        [$days, $hours, $mins] = [intdiv($minutes, 1440), intdiv($minutes % 1440, 60), $minutes % 60];

        return match (true) {
            $days > 0 => $days.' '.($days === 1 ? 'day' : 'days').($hours > 0 ? ' '.$hours.' '.($hours === 1 ? 'hour' : 'hours') : ''),
            $hours > 0 => $hours.' '.($hours === 1 ? 'hour' : 'hours'),
            default => $mins.' '.($mins === 1 ? 'minute' : 'minutes'),
        };
    }

    /** Delivered on or before its promised date? Null while it is not delivered. */
    public function onTime(Shipment $shipment): ?bool
    {
        return $shipment->status === 'delivered' && $shipment->delivered_at !== null ? $shipment->delivered_at->toDateString() <= $shipment->promised_by->toDateString() : null;
    }

    /** Whole days past the promised date for a shipment still on its way (0 when it is not late). */
    public function daysLate(Shipment $shipment, CarbonInterface $today): int
    {
        return $shipment->isLate($today) ? (int) $shipment->promised_by->copy()->startOfDay()->diffInDays($today->copy()->startOfDay()) : 0;
    }

    /**
     * Per carrier, for shipments dispatched between two dates, out of a query the caller has restricted (ShipmentAccess).
     *
     * @param  Builder<Shipment>  $restricted
     * @return list<array{carrier_id: int, carrier: string, kind: string, shipments: int, delivered: int, on_time: int, on_time_percent: string|null, average_hours: string|null, failed_attempts: int, returned: int, lost: int, on_the_way: int, freight: string}>
     */
    public function byCarrier(Builder $restricted, string $from, string $to): array
    {
        // failed attempts per shipment, joined onto the restricted rows only (never counted over shipments the person cannot see)
        $attempts = DB::table('shipment_events')->where('status', 'failed_attempt')->groupBy('shipment_id')->selectRaw('shipment_id, count(*) as n');

        $rows = (clone $restricted)->toBase()
            ->join('carriers', 'carriers.id', '=', 'shipments.carrier_id')
            ->leftJoinSub($attempts, 'fa', 'fa.shipment_id', '=', 'shipments.id')
            ->whereNotNull('shipments.dispatched_at')->whereBetween(DB::raw('DATE(shipments.dispatched_at)'), [$from, $to])
            ->groupBy('carriers.id', 'carriers.name', 'carriers.kind')
            ->selectRaw('carriers.id as carrier_id, carriers.name as carrier, carriers.kind as kind, count(*) as shipments,'
                ." sum(case when shipments.status = 'delivered' then 1 else 0 end) as delivered,"
                .' sum(coalesce('.self::ON_TIME_SQL.', 0)) as on_time,'
                ." avg(case when shipments.status = 'delivered' then ".self::HOURS_SQL.' end) as average_hours,'
                .' coalesce(sum(fa.n), 0) as failed_attempts,'
                ." sum(case when shipments.status = 'returned' then 1 else 0 end) as returned,"
                ." sum(case when shipments.status = 'lost' then 1 else 0 end) as lost,"
                ." sum(case when shipments.status in ('dispatched', 'in_transit', 'out_for_delivery', 'failed_attempt') then 1 else 0 end) as on_the_way,"
                .' coalesce(sum(shipments.freight_amount), 0) as freight')
            ->orderBy('carriers.name')->get();

        return $rows->map(function ($r): array {
            $delivered = (int) $r->delivered;

            return [
                'carrier_id' => (int) $r->carrier_id, 'carrier' => (string) $r->carrier, 'kind' => (string) $r->kind, 'shipments' => (int) $r->shipments, 'delivered' => $delivered,
                'on_time' => (int) $r->on_time, 'on_time_percent' => $delivered > 0 ? bcadd(bcdiv(bcmul((string) $r->on_time, '100', 4), (string) $delivered, 4), '0.05', 1) : null,
                'average_hours' => $r->average_hours === null ? null : bcadd((string) $r->average_hours, '0.05', 1),
                'failed_attempts' => (int) $r->failed_attempts, 'returned' => (int) $r->returned, 'lost' => (int) $r->lost, 'on_the_way' => (int) $r->on_the_way,
                'freight' => bcadd((string) $r->freight, '0', 2),
            ];
        })->all();
    }
}
