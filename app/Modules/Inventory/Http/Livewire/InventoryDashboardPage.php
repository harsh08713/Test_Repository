<?php

namespace App\Modules\Inventory\Http\Livewire;

use App\Models\User;
use App\Modules\Analytics\Http\Livewire\Concerns\ModuleDashboardFilters;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\InventoryDashboard;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The inventory dashboard (`InventoryDashboard`): for whoever may see stock, at their branches. Stock is a position today, so there is no period — only a branch.
 */
#[Title('Inventory dashboard')]
class InventoryDashboardPage extends Component
{
    use ModuleDashboardFilters;

    public function mount(): void
    {
        Gate::authorize('viewAny', Batch::class);
    }

    public function render(InventoryDashboard $dashboard): View
    {
        Gate::authorize('viewAny', Batch::class);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $branches = $this->branchOptions();

        return view('inventory.dashboard', [
            'data' => $dashboard->build($user, $this->chosenBranch($branches)),
            'branches' => $branches,
        ]);
    }
}
