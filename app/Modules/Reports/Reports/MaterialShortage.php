<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Production\Services\MaterialPlanner;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Support\Collection;
use stdClass;

/**
 * What the open production orders still need against what is on hand, due from suppliers and being made — the material plan's own figures (`MaterialPlanner`), cumulative over every open order, so
 * the page, the export and the screen can never disagree. Nothing is ordered.
 */
final class MaterialShortage extends Report
{
    private const ACTIONS = ['buy' => 'Buy', 'make' => 'Make', 'covered' => 'Covered'];

    public function key(): string
    {
        return 'material-shortage';
    }

    public function title(): string
    {
        return 'Material shortage';
    }

    public function description(): string
    {
        return 'What every open production order still needs of each item against stock, what is due from suppliers and what is being made: the shortage, whether to buy or make it, the date to order by and an estimate of the purchase value.';
    }

    public function group(): string
    {
        return 'Production';
    }

    public function permission(): string
    {
        return 'production_order.view';
    }

    /** The plan shows stock and supplier orders, so it needs the right to see stock as well. */
    public function canRun(User $user): bool
    {
        return parent::canRun($user) && $user->can('stock.view');
    }

    public function filters(): array
    {
        return ['branch', 'choice'];
    }

    public function choiceLabel(): string
    {
        return 'Show';
    }

    public function choices(): array
    {
        return ['short' => 'Only what is short', 'all' => 'Everything the orders need'];
    }

    public function defaultChoice(): string
    {
        return 'short';
    }

    public function startsOnThisMonth(): bool
    {
        return false;
    }

    public function note(): string
    {
        return 'Cumulative over every open production order (draft, released or in progress), counting only stock that can be used (not expired or on hold). A short item that has a bill of its own is shown as "Make" and its components are added to the list. Not time-phased: it does not forecast when stock runs out. Quantities are in each item’s base unit; the value is an estimate at current cost.';
    }

    public function columns(): array
    {
        return [
            new C('item_code', 'Code'), new C('item_name', 'Item'), new C('location_name', 'Branch'), new C('unit', 'Unit'),
            new C('required', 'Required'), new C('on_hand', 'Usable stock'), new C('on_order', 'Due on orders'), new C('in_production', 'Being made'), new C('shortage', 'Shortage'),
            new C('action_label', 'Action'), new C('needed_by', 'Needed by', C::DATE), new C('order_by', 'Order by', C::DATE), new C('supplier_name', 'Supplier'), new C('value', 'Estimated value', C::MONEY),
            new C('needed_for', 'Needed for'),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $trim = fn (string $q): string => rtrim(rtrim($q, '0'), '.') ?: '0';
        $all = ($input->choice ?? $this->defaultChoice()) === 'all';

        return collect(app(MaterialPlanner::class)->plan(null, [], $input->branch)['rows'])
            ->filter(fn (array $r): bool => $all || $r['action'] !== 'covered')
            ->map(fn (array $r): stdClass => $this->asRow([
                ...$r, 'required' => $trim($r['required']), 'on_hand' => $trim($r['on_hand']), 'on_order' => $trim($r['on_order']), 'in_production' => $trim($r['in_production']), 'shortage' => $trim($r['shortage']),
                'action_label' => self::ACTIONS[$r['action']] ?? $r['action'],
            ]))->values();
    }

    public function summary(ReportInput $input, User $user): array
    {
        $plan = app(MaterialPlanner::class)->plan(null, [], $input->branch);
        $out = ['Open orders' => number_format(count($plan['orders'])), 'Items short' => number_format($plan['short']), 'Estimated purchase value (₹)' => number_format((float) $plan['estimate'], 2)];

        if ($plan['estimate_missing'] > 0) {
            $out['Short items with no cost'] = number_format($plan['estimate_missing']);
        }

        return $out;
    }
}
