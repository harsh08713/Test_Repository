<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Production\Models\Bom;
use App\Modules\Production\Services\BomCosting;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Support\Collection;
use stdClass;

/** What every approved, active bill of materials costs to make, in material, against the finished item's standard cost — `BomCosting`'s own sheet, so the bill's page and this list agree. */
final class BomCostSheet extends Report
{
    public function key(): string
    {
        return 'bom-cost-sheet';
    }

    public function title(): string
    {
        return 'Product BOM costing';
    }

    public function description(): string
    {
        return 'The material cost of each approved, active bill of materials — sub-assemblies rolled up from their own bills — the cost of one unit and how it compares with the item’s standard cost.';
    }

    public function group(): string
    {
        return 'Production';
    }

    public function permission(): string
    {
        return 'bom.view';
    }

    /** A bill's cost is its own right (`bom.view_cost`): knowing the bill is not the same as knowing what every component costs. */
    public function canRun(User $user): bool
    {
        return parent::canRun($user) && $user->can('bom.view_cost');
    }

    public function filters(): array
    {
        return ['branch'];
    }

    public function startsOnThisMonth(): bool
    {
        return false;
    }

    public function note(): string
    {
        return 'Material cost only: labour and overhead are not on a bill, so they are not in this figure. Each raw material is costed by the company’s costing method (the stock’s moving average, else the item’s standard cost); choose a branch to cost at that branch’s stock. A component with no cost at all is left out and the bill is marked incomplete — never counted as zero.';
    }

    public function columns(): array
    {
        return [
            new C('code', 'Bill'), new C('item_name', 'Finished item'), new C('output', 'Makes'), new C('unit', 'Unit'), new C('total', 'Material cost', C::MONEY), new C('per_unit', 'Cost per unit'),
            new C('standard_cost', 'Standard cost'), new C('variance_percent', 'Against standard', C::PERCENT), new C('state', 'Costing'),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $costing = app(BomCosting::class);

        return Bom::query()->usable()->with(['item:id,code,name,base_unit_id,standard_cost', 'item.baseUnit:id,code'])->orderBy('code')->orderBy('id')->get()
            ->map(function (Bom $bom) use ($costing, $input): stdClass {
                $sheet = $costing->sheet($bom, $input->branch);

                return $this->asRow([
                    'code' => $bom->code, 'item_name' => $bom->item?->name, 'output' => $this->plain($sheet['output']), 'unit' => $bom->item?->baseUnit?->code, 'total' => $sheet['total'],
                    'per_unit' => $sheet['per_unit'] === null ? null : $this->plain($sheet['per_unit'], 2), 'standard_cost' => $sheet['standard_cost'] === null ? null : $this->plain($sheet['standard_cost'], 2),
                    'variance_percent' => $sheet['variance_percent'], 'state' => $sheet['complete'] ? 'Complete' : $sheet['missing'].' without a cost',
                ]);
            })->values();
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->collection($input, $user);

        return ['Bills costed' => number_format($rows->count()), 'Incomplete (a component has no cost)' => number_format($rows->where('state', '!=', 'Complete')->count())];
    }
}
