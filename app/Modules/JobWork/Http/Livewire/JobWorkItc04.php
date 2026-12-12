<?php

namespace App\Modules\JobWork\Http\Livewire;

use App\Models\User;
use App\Modules\JobWork\Services\Itc04Statement;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The ITC-04 working for a filing period (or any dates): Table 4 (sent), Table 5A (received back, against the original challans), what is still out past the
 * time allowed, and what the records lack for the form. Read-only; the exports are the two ITC-04 reports with the same dates. Needs `job_work.view`; the
 * orders are those of the person's own branches.
 */
#[Title('ITC-04 working')]
class JobWorkItc04 extends Component
{
    #[Url(as: 'period')]
    public string $period = '';

    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'to')]
    public string $to = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    public function mount(Itc04Statement $statement): void
    {
        abort_unless(Auth::user()?->can('job_work.view') === true, 403);

        if ($this->period === '' && $this->from === '' && $this->to === '') {
            $this->period = (string) array_key_first($statement->periods());
        }

        $this->applyPeriod($statement);
    }

    public function updatedPeriod(): void
    {
        $this->applyPeriod(app(Itc04Statement::class));
    }

    public function updatedFrom(): void
    {
        $this->period = '';
    }

    public function updatedTo(): void
    {
        $this->period = '';
    }

    private function applyPeriod(Itc04Statement $statement): void
    {
        $periods = $statement->periods();

        if (isset($periods[$this->period])) {
            $this->from = $periods[$this->period]['from'];
            $this->to = $periods[$this->period]['to'];
        }
    }

    public function render(Itc04Statement $statement): View
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $valid = fn (string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        $branches = Location::query()->orderBy('name')->pluck('name', 'id')->all();     // the branch scope: only those the person works in
        $branch = ctype_digit($this->branch) && array_key_exists((int) $this->branch, $branches) ? (int) $this->branch : null;
        $problem = ! $valid($this->from) || ! $valid($this->to) ? 'Choose a period, or two dates.' : ($this->from > $this->to ? 'The “to” date is before the “from” date.' : null);

        return view('job-work.itc04', [
            'periods' => $statement->periods(),
            'branchOptions' => $branches,
            'dateProblem' => $problem,
            'statement' => $problem === null ? $statement->build($this->from, $this->to, $branch) : null,
            'reportQuery' => array_filter(['from' => $this->from, 'to' => $this->to, 'branch' => $branch]),
            'canReport' => $user->can('report.view'),
        ]);
    }
}
