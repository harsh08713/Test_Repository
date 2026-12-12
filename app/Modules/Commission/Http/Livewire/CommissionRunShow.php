<?php

namespace App\Modules\Commission\Http\Livewire;

use App\Models\User;
use App\Modules\Commission\Models\CommissionRun;
use App\Modules\Commission\Models\CommissionRunLine;
use App\Modules\Commission\Services\CommissionRunService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/** One commission run: its scheme version and period, what each person earned and what this run pays them, and the lines; sent for approval and decided on the approval panel. Needs `commission.view_all`. */
#[Title('Commission run')]
class CommissionRunShow extends Component
{
    #[Locked]
    public int $runId = 0;

    public string $person = '';

    public function mount(CommissionRun $run): void
    {
        Gate::authorize('view', $run);
        $this->runId = $run->id;
    }

    public function render(CommissionRunService $service): View
    {
        $run = CommissionRun::query()->with(['plan', 'planVersion', 'calculator:id,name'])->findOrFail($this->runId);
        Gate::authorize('view', $run);
        $people = $service->people($run);

        return view('commission.run', [
            'run' => $run,
            'shares' => $people,
            'names' => User::query()->whereIn('id', array_column($people, 'user_id'))->pluck('name', 'id')->all(),
            'lines' => CommissionRunLine::query()->where('commission_run_id', $run->id)->when(ctype_digit($this->person), fn ($q) => $q->where('user_id', (int) $this->person))
                ->orderBy('user_id')->orderBy('document_date')->orderBy('id')->limit(300)->get(),
            'lineCount' => CommissionRunLine::query()->where('commission_run_id', $run->id)->count(),
        ]);
    }
}
