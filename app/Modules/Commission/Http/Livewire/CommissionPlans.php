<?php

namespace App\Modules\Commission\Http\Livewire;

use App\Models\User;
use App\Modules\Commission\Models\CommissionPlan;
use App\Modules\Commission\Models\CommissionPlanVersion;
use App\Modules\Commission\Services\CommissionPlanService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;

/** The company's incentive schemes and the version each pays by today. A scheme is made here (with `commission.edit`) and its rates are set on its own page. */
#[Title('Commission schemes')]
class CommissionPlans extends Component
{
    public string $code = '';

    public string $name = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('commission.view') === true, 403);
    }

    public function createPlan(CommissionPlanService $service): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $this->resetErrorBag();

        try {
            $plan = $service->create(['code' => $this->code, 'name' => $this->name], $user);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->redirectRoute('commission.plans.show', $plan->id, navigate: true);
    }

    public function render(): View
    {
        $today = now()->toDateString();

        return view('commission.plans', [
            'plans' => CommissionPlan::query()->orderBy('code')->get(),
            'current' => CommissionPlanVersion::query()->where('state', 'published')->where('effective_from', '<=', $today)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))->get()->keyBy('commission_plan_id'),
            'canEdit' => Auth::user()?->can('commission.edit') === true,
        ]);
    }
}
