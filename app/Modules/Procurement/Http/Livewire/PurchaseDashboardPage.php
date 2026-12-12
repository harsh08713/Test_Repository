<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Models\User;
use App\Modules\Analytics\Http\Livewire\Concerns\ModuleDashboardFilters;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Services\PurchaseDashboard;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The purchase dashboard (`PurchaseDashboard`): for whoever may see purchase orders, at their branches. */
#[Title('Purchase dashboard')]
class PurchaseDashboardPage extends Component
{
    use ModuleDashboardFilters;

    public function mount(): void
    {
        Gate::authorize('viewAny', PurchaseOrder::class);
    }

    public function render(PurchaseDashboard $dashboard): View
    {
        Gate::authorize('viewAny', PurchaseOrder::class);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        [$from, $to, $label] = $this->window();
        $branches = $this->branchOptions();

        return view('procurement.dashboard', [
            'data' => $dashboard->build($user, $from, $to, $this->chosenBranch($branches)),
            'from' => $from, 'to' => $to, 'periodLabel' => $label, 'periods' => $this->periods(), 'branches' => $branches,
        ]);
    }
}
