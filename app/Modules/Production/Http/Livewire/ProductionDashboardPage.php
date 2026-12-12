<?php

namespace App\Modules\Production\Http\Livewire;

use App\Models\User;
use App\Modules\Analytics\Http\Livewire\Concerns\ModuleDashboardFilters;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\ProductionDashboard;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The production dashboard (`ProductionDashboard`): for whoever may see production orders, at their branches. */
#[Title('Production dashboard')]
class ProductionDashboardPage extends Component
{
    use ModuleDashboardFilters;

    public function mount(): void
    {
        Gate::authorize('viewAny', ProductionOrder::class);
    }

    public function render(ProductionDashboard $dashboard): View
    {
        Gate::authorize('viewAny', ProductionOrder::class);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        [$from, $to, $label] = $this->window();
        $branches = $this->branchOptions();

        return view('production.dashboard', [
            'data' => $dashboard->build($user, $from, $to, $this->chosenBranch($branches)),
            'from' => $from, 'to' => $to, 'periodLabel' => $label, 'periods' => $this->periods(), 'branches' => $branches,
            'canPlan' => $user->can('production_order.view') && $user->can('stock.view'),
        ]);
    }
}
