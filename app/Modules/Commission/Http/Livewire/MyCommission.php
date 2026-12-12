<?php

namespace App\Modules\Commission\Http\Livewire;

use App\Models\User;
use App\Modules\Commission\Models\CommissionRun;
use App\Modules\Commission\Models\CommissionRunLine;
use App\Modules\Commission\Services\CommissionRunService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A person's own commission: their share of every **approved** run — what the run gave them, what an earlier approved run of the same period had already given, and so what this one pays —
 * and, on request, the lines it was made of. Only their own; nobody else's figure is on this page.
 */
#[Title('My commission')]
class MyCommission extends Component
{
    #[Locked]
    public int $openRun = 0;

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('commission.view') === true, 403);
    }

    public function toggleRun(int $run): void
    {
        $this->openRun = $this->openRun === $run ? 0 : $run;
    }

    public function render(CommissionRunService $runs): View
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        // approved runs of every scheme and period in which an approved run credited this person — so an adjustment that took everything back (and so has no line of theirs) is shown too
        $approved = CommissionRun::query()->with('plan:id,code,name')->where('approval_status', 'approved')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('commission_run_lines as l')->join('commission_runs as r2', 'r2.id', '=', 'l.commission_run_id')
                ->where('l.user_id', $user->id)->where('r2.approval_status', 'approved')->whereColumn('r2.commission_plan_id', 'commission_runs.commission_plan_id')
                ->whereColumn('r2.period_from', 'commission_runs.period_from')->whereColumn('r2.period_to', 'commission_runs.period_to'))
            ->orderByDesc('period_from')->orderByDesc('run_version')->limit(48)->get();

        $statements = $approved->map(function (CommissionRun $run) use ($runs, $user) {
            $mine = collect($runs->people($run))->firstWhere('user_id', $user->id);

            return ['run' => $run, 'share' => $mine ?? ['base' => '0.00', 'commission' => '0.00', 'before' => '0.00', 'payable' => '0.00']];
        });

        return view('commission.mine', [
            'statements' => $statements,
            'lines' => $this->openRun === 0 ? collect() : CommissionRunLine::query()->where('commission_run_id', $this->openRun)->where('user_id', $user->id)
                ->whereIn('commission_run_id', $approved->pluck('id'))->orderBy('document_date')->orderBy('id')->limit(500)->get(),
            'seesAll' => $user->can('commission.view_all'),
        ]);
    }
}
