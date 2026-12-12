<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Delivery\Models\Carrier;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Services\ShipmentAccess;
use App\Modules\Delivery\Services\ShipmentFigures;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Support\Collection;
use stdClass;

/** How each carrier did with the shipments it was given in the period — `ShipmentFigures::byCarrier()` over the shipments the person may see, so the figures agree everywhere. */
final class CarrierPerformanceReport extends Report
{
    public function key(): string
    {
        return 'carrier-performance';
    }

    public function title(): string
    {
        return 'Carrier performance';
    }

    public function description(): string
    {
        return 'Per courier, transporter or delivery platform: shipments dispatched, delivered, on time and its share, the average hours to deliver, failed attempts, returned, lost, still on the way, and the freight paid.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function permission(): string
    {
        return 'shipment.view';
    }

    public function canRun(User $user): bool
    {
        return $user->can('report.view') && ($user->can('shipment.view') || $user->can('shipment.view_all'));
    }

    public function filters(): array
    {
        return ['date', 'branch'];
    }

    public function dateLabel(): string
    {
        return 'Dispatched between';
    }

    public function note(): string
    {
        return 'Shipments dispatched in the period. On time = delivered on or before the promised date, as a share of those delivered. Hours = from dispatch to delivery. With no dates the last ninety days are used.';
    }

    public function columns(): array
    {
        return [
            new C('carrier', 'Carrier'), new C('kind_label', 'Kind'), new C('shipments', 'Dispatched', C::NUMBER), new C('delivered', 'Delivered', C::NUMBER), new C('on_time', 'On time', C::NUMBER),
            new C('on_time_percent', 'On time', C::PERCENT), new C('average_hours', 'Avg hours to deliver', C::NUMBER), new C('failed_attempts', 'Failed attempts', C::NUMBER),
            new C('returned', 'Returned', C::NUMBER), new C('lost', 'Lost', C::NUMBER), new C('on_the_way', 'Still on the way', C::NUMBER), new C('freight', 'Freight (₹)', C::MONEY),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $query = app(ShipmentAccess::class)->restrict(Shipment::query(), $user)->when($input->branch !== null, fn ($q) => $q->where('shipments.location_id', $input->branch));

        return collect(app(ShipmentFigures::class)->byCarrier($query, $input->from ?? now()->subDays(89)->toDateString(), $input->to ?? now()->toDateString()))
            ->map(fn (array $r): stdClass => $this->asRow($r + ['kind_label' => Carrier::KINDS[$r['kind']] ?? $r['kind']]))->values();
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->collection($input, $user);
        $delivered = (int) $rows->sum('delivered');

        return [
            'Carriers' => number_format($rows->count()),
            'Dispatched' => number_format((int) $rows->sum('shipments')),
            'On time' => $delivered > 0 ? number_format((int) $rows->sum('on_time') * 100 / $delivered, 1).' %' : '—',
        ];
    }
}
