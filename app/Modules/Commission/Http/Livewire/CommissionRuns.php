<?php

namespace App\Modules\Commission\Http\Livewire;

use App\Models\User;
use App\Modules\Commission\Models\CommissionPlan;
use App\Modules\Commission\Models\CommissionRun;
use App\Modules\Commission\Services\CommissionRunService;
use App\Modules\CRM\Exceptions\FieldRuleException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/** Every commission run (who earned what is on each run's page) and calculating a scheme for a period. Needs `commission.view_all`. */
#[Title('Commission runs')]
class CommissionRuns extends Component
{
    use WithPagination;

    public string $planChoice = '';

    public string $from = '';

    public string $to = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', CommissionRun::class);
        $this->from = now()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $this->to = now()->subMonthNoOverflow()->endOfMonth()->toDateString();
    }

    public function calculateRun(CommissionRunService $service): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $this->resetErrorBag();
        $plan = ctype_digit($this->planChoice) ? CommissionPlan::query()->find((int) $this->planChoice) : null;

        if ($plan === null) {
            $this->addError('planChoice', 'Choose a scheme.');

            return;
        }

        try {
            $run = $service->calculate($plan, $this->from, $this->to, $user);
        } catch (ValidationException $e) {
            $this->addError('period', collect($e->errors())->flatten()->first() ?? 'Check the period.');

            return;
        } catch (FieldRuleException $e) {
            $this->addError('period', $e->getMessage());

            return;
        } catch (AuthorizationException) {
            abort(403);
        }

        session()->flash('status', 'Calculated: '.$run->run_number.'. Check it, then send it for approval.');
        $this->redirectRoute('commission.runs.show', $run->id, navigate: true);
    }

    public function render(): View
    {
        return view('commission.runs', [
            'runs' => CommissionRun::query()->with('plan:id,code,name')->orderByDesc('period_from')->orderByDesc('id')->paginate(25),
            'plans' => CommissionPlan::query()->where('status', 'active')->orderBy('code')->pluck('name', 'id')->all(),
            'canCalculate' => Gate::allows('create', CommissionRun::class),
        ]);
    }
}
