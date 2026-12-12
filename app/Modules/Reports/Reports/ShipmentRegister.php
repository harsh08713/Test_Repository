<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Services\ShipmentAccess;
use App\Modules\Delivery\Services\ShipmentFigures;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shipments booked in the period that the person may see (ShipmentAccess, the list's own reach): to whom, by which carrier and tracking number, promised by, when
 * dispatched and delivered, how long it took (ShipmentFigures' SQL twin) and whether it was on time.
 */
final class ShipmentRegister extends Report
{
    public function key(): string
    {
        return 'shipments';
    }

    public function title(): string
    {
        return 'Shipments and delivery times';
    }

    public function description(): string
    {
        return 'Every shipment of an invoice: the customer and city, the carrier and tracking number, the promised date, when it was dispatched and delivered, the hours it took, on time or late, and where it stands.';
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
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Booked on';
    }

    public function choiceLabel(): string
    {
        return 'Status';
    }

    public function choices(): array
    {
        return Shipment::STATUSES;
    }

    public function note(): string
    {
        return 'Hours = from dispatch to delivery. On time = delivered on or before the promised date. A shipment still on its way past that date is late.';
    }

    public function columns(): array
    {
        return [
            new C('shipment_number', 'Shipment'), new C('booked_on', 'Booked', C::DATE), new C('branch', 'From'), new C('invoice_number', 'Invoice'), new C('customer_name', 'Customer'),
            new C('city', 'City'), new C('pin_code', 'PIN'), new C('carrier_name', 'Carrier'), new C('tracking_number', 'Tracking number'), new C('promised_by', 'Promised by', C::DATE),
            new C('dispatched_at', 'Dispatched', C::DATETIME), new C('delivered_at', 'Delivered', C::DATETIME), new C('hours', 'Hours', C::NUMBER), new C('on_time_label', 'On time'),
            new C('status_label', 'Status'), new C('received_by', 'Received by'), new C('freight_amount', 'Freight (₹)', C::MONEY),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        $query = app(ShipmentAccess::class)->restrict(Shipment::query(), $user)
            ->join('carriers', 'carriers.id', '=', 'shipments.carrier_id')
            ->leftJoin('locations', 'locations.id', '=', 'shipments.location_id')
            ->leftJoin('sales_invoices', 'sales_invoices.id', '=', 'shipments.sales_invoice_id')
            ->select([
                'shipments.id', 'shipments.shipment_number', 'shipments.customer_name', 'shipments.city', 'shipments.pin_code', 'shipments.tracking_number', 'shipments.promised_by',
                'shipments.dispatched_at', 'shipments.delivered_at', 'shipments.status', 'shipments.received_by', 'shipments.freight_amount',
                'carriers.name as carrier_name', 'locations.name as branch', 'sales_invoices.invoice_number',
            ])
            ->selectRaw('DATE(shipments.created_at) as booked_on, '.ShipmentFigures::HOURS_SQL.' as transit_hours, '.ShipmentFigures::ON_TIME_SQL.' as on_time_flag');

        $this->between($query, 'shipments.created_at', $input, true);
        $input->branch === null || $query->where('shipments.location_id', $input->branch);
        $input->choice === null || $query->where('shipments.status', $input->choice);

        return $query->orderByDesc('shipments.created_at')->orderByDesc('shipments.id');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);
        $hours = data_get($row, 'transit_hours');
        $flag = data_get($row, 'on_time_flag');

        $out['hours'] = data_get($row, 'status') === 'delivered' && $hours !== null ? bcadd((string) $hours, '0.05', 1) : null;
        $out['on_time_label'] = $flag === null ? '' : ((int) $flag === 1 ? 'Yes' : 'No');
        $out['status_label'] = Shipment::STATUSES[(string) data_get($row, 'status')] ?? '';

        return $out;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $t = $this->totals($this->query($input, $user), "count(*) as shipments, sum(case when shipments.status = 'delivered' then 1 else 0 end) as delivered, sum(coalesce(".ShipmentFigures::ON_TIME_SQL.', 0)) as on_time');
        $delivered = (int) ($t->delivered ?? 0);

        return [
            'Shipments' => number_format((int) ($t->shipments ?? 0)),
            'Delivered' => number_format($delivered),
            'On time' => $delivered > 0 ? number_format((int) ($t->on_time ?? 0) * 100 / $delivered, 1).' %' : '—',
        ];
    }
}
