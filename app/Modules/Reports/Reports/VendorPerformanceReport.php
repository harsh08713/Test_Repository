<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Procurement\Services\VendorPerformance;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Support\Format;
use Illuminate\Support\Collection;
use stdClass;

/** Each supplier's delivery, quality and price marks and its score and grade over the period — `VendorPerformance`'s own figures, so the page and the export agree. */
final class VendorPerformanceReport extends Report
{
    public function key(): string
    {
        return 'vendor-performance';
    }

    public function title(): string
    {
        return 'Vendor performance';
    }

    public function description(): string
    {
        return 'Every supplier’s on-time delivery, quality of goods accepted and price against standard cost, with a weighted score and a grade (A–D).';
    }

    public function group(): string
    {
        return 'Procurement';
    }

    public function permission(): string
    {
        return 'purchase_order.view';
    }

    public function filters(): array
    {
        return ['date', 'branch'];
    }

    public function dateLabel(): string
    {
        return 'Received between';
    }

    public function note(): string
    {
        return 'Approved receipts and approved, uncancelled orders only. On time = received on or before the order’s expected date; a line still owing past that date counts as late. Quality = value accepted ÷ value received. Price = value ordered ÷ the same quantities at standard cost. The weights and grade cut-offs are company settings. With no dates the last twelve months are used.';
    }

    public function columns(): array
    {
        return [
            new C('supplier_name', 'Supplier'), new C('deliveries', 'Lines received', C::NUMBER), new C('on_time', 'On time', C::NUMBER), new C('late', 'Late', C::NUMBER), new C('overdue_open', 'Overdue, still open', C::NUMBER),
            new C('average_days_late', 'Avg days late'), new C('on_time_percent', 'On time', C::PERCENT), new C('quality_percent', 'Accepted', C::PERCENT), new C('rejected_value', 'Rejected value', C::MONEY),
            new C('price_index', 'Price vs standard', C::PERCENT), new C('score', 'Score'), new C('grade', 'Grade'),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        [$from, $to] = self::period($input);

        return collect(app(VendorPerformance::class)->forPeriod($from, $to, $input->branch))->map(fn (array $r): stdClass => $this->asRow($r))->values();
    }

    /**
     * The dates asked for, or the last twelve months.
     *
     * @return array{0: string, 1: string}
     */
    public static function period(ReportInput $input): array
    {
        return [$input->from ?? now()->subYear()->addDay()->toDateString(), $input->to ?? now()->toDateString()];
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->collection($input, $user);
        $rated = $rows->filter(fn (stdClass $r): bool => $r->score !== null);

        return [
            'Suppliers' => number_format($rows->count()),
            'Rated' => number_format($rated->count()),
            'Grade D' => number_format($rows->where('grade', 'D')->count()),
            'Average score' => $rated->isEmpty() ? '—' : Format::number((float) $rated->avg(fn (stdClass $r): float => (float) $r->score), 1),
        ];
    }
}
