<?php

namespace App\Modules\Production\Http\Livewire;

use App\Modules\Inventory\Models\Batch;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Production\Models\Bom;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\MaterialPlanner;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * What the open production orders still need against stock, what is due and what is being made — and what to do about the shortage. It only proposes: nothing is ordered or planned from here.
 * Scope is every open order together (cumulative), one order, or "what if we make…" a quantity of a finished item that has a bill.
 */
#[Title('Material plan')]
class MaterialPlan extends Component
{
    public const MAX_WHAT_IF = 5;

    /** all = every open order; order = one order; what_if = the quantities typed below, with no order at all */
    #[Url(as: 'scope')]
    public string $scope = 'all';

    #[Url(as: 'order')]
    public string $orderId = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    #[Url(as: 'show')]
    public string $show = 'short';

    /** @var array<int, array<string, mixed>> what the browser sends back is not trusted: every value is checked in render() */
    public array $whatIf = [];

    public function mount(): void
    {
        // The plan shows what orders need and what stock there is, so it needs the right to see both.
        Gate::authorize('viewAny', ProductionOrder::class);
        Gate::authorize('viewAny', Batch::class);

        $this->whatIf = [['item_id' => '', 'quantity' => '', 'location_id' => '']];
    }

    public function addLine(): void
    {
        if (count($this->whatIf) < self::MAX_WHAT_IF) {
            $this->whatIf[] = ['item_id' => '', 'quantity' => '', 'location_id' => ''];
        }
    }

    public function removeLine(int $index): void
    {
        unset($this->whatIf[$index]);
        $this->whatIf = array_values($this->whatIf) ?: [['item_id' => '', 'quantity' => '', 'location_id' => '']];
    }

    public function render(MaterialPlanner $planner): View
    {
        $branches = Location::query()->orderBy('name')->pluck('name', 'id')->all();   // only the branches this person works in
        $branch = ctype_digit($this->branch) && isset($branches[(int) $this->branch]) ? (int) $this->branch : null;

        $open = ProductionOrder::query()->whereIn('state', MaterialPlanner::OPEN_STATES)->orderBy('planned_start')->orderBy('id')->get(['id', 'order_number', 'item_name', 'planned_quantity']);
        $makeable = Bom::query()->usable()->with('item:id,name')->orderBy('code')->get()->mapWithKeys(fn (Bom $b): array => [(int) $b->item_id => (string) $b->item?->name])->all();

        $scope = in_array($this->scope, ['all', 'order', 'what_if'], true) ? $this->scope : 'all';
        $orderIds = null;
        $whatIf = [];
        $problem = null;

        if ($scope === 'order') {
            $orderIds = ctype_digit($this->orderId) && $open->contains('id', (int) $this->orderId) ? [(int) $this->orderId] : [];
            $problem = $orderIds === [] ? 'Choose one of the open production orders.' : null;
        } elseif ($scope === 'what_if') {
            $orderIds = [];

            foreach ($this->whatIf as $i => $line) {
                $item = trim((string) ($line['item_id'] ?? ''));
                $qty = trim((string) ($line['quantity'] ?? ''));
                $at = trim((string) ($line['location_id'] ?? ''));

                if ($item === '' && $qty === '') {
                    continue;
                }

                if (! ctype_digit($item) || ! isset($makeable[(int) $item]) || preg_match('/^\d{1,12}(\.\d{1,3})?$/', $qty) !== 1 || bccomp($qty, '0', 3) <= 0 || ! ctype_digit($at) || ! isset($branches[(int) $at])) {
                    $problem = 'Row '.($i + 1).': choose an item that has an approved bill, a branch, and a quantity greater than zero (up to 3 decimals).';

                    continue;
                }

                $whatIf[] = ['item_id' => (int) $item, 'quantity' => $qty, 'location_id' => (int) $at];
            }
        }

        $plan = $problem !== null && $scope === 'order' ? ['rows' => [], 'orders' => [], 'short' => 0, 'estimate' => '0.00', 'estimate_missing' => 0] : $planner->plan($orderIds, $whatIf, $branch);
        $rows = $this->show === 'all' ? $plan['rows'] : array_values(array_filter($plan['rows'], fn (array $r): bool => $r['action'] !== 'covered'));

        return view('production.material-plan', [
            'plan' => $plan, 'rows' => $rows, 'mode' => $scope, 'branches' => $branches, 'open' => $open, 'makeable' => $makeable, 'problem' => $problem,
            'canOrder' => Gate::allows('create', PurchaseOrder::class),
            'canMake' => Gate::allows('create', ProductionOrder::class),
        ]);
    }
}
