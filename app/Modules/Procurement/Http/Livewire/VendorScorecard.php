<?php

namespace App\Modules\Procurement\Http\Livewire;

use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Services\VendorPerformance;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/** Each supplier's delivery, quality and price marks, score and grade over a period (default: the last twelve months). Read-only: it rates the figures and decides nothing about a supplier. */
#[Title('Vendor performance')]
class VendorScorecard extends Component
{
    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'to')]
    public string $to = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', PurchaseOrder::class);
    }

    public function render(VendorPerformance $performance, TenantContext $tenant): View
    {
        $valid = fn (string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && Carbon::hasFormat($d, 'Y-m-d') && Carbon::parse($d)->format('Y-m-d') === $d;
        $to = $valid($this->to) ? $this->to : now()->toDateString();
        $from = $valid($this->from) ? $this->from : Carbon::parse($to)->subYear()->addDay()->toDateString();
        $problem = null;

        if ($from > $to) {
            $problem = 'The “from” date is after the “to” date, so the last twelve months are shown.';
            $to = now()->toDateString();
            $from = Carbon::parse($to)->subYear()->addDay()->toDateString();
        }

        $branches = Location::query()->orderBy('name')->pluck('name', 'id')->all();   // only the branches this person works in
        $branch = ctype_digit($this->branch) && isset($branches[(int) $this->branch]) ? (int) $this->branch : null;

        return view('procurement.vendor-performance', [
            'rows' => $performance->forPeriod($from, $to, $branch), 'weights' => $performance->weights((int) $tenant->activeCompanyId()),
            'start' => $from, 'end' => $to, 'branches' => $branches, 'problem' => $problem,
        ]);
    }
}
