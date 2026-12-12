<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Commission\Models\CommissionRun;
use App\Modules\Commission\Services\CommissionRunService;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Support\Collection;
use stdClass;

/**
 * What approved commission runs pay, per person — the figures payroll or the accounts package takes. Each person's share is worked out by `CommissionRunService::people` (the run page shows the
 * same). Someone with `commission.view_all` sees everyone; anyone else sees only their own lines. Read only.
 */
final class CommissionPayable extends Report
{
    public function key(): string
    {
        return 'commission-payable';
    }

    public function title(): string
    {
        return 'Commission payable';
    }

    public function description(): string
    {
        return 'What each approved commission run pays each salesperson: the sales counted, the commission for the period, what was approved before and what this run adds.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function permission(): string
    {
        return 'commission.view';
    }

    public function filters(): array
    {
        return ['date'];
    }

    public function dateLabel(): string
    {
        return 'Approved on';
    }

    public function note(): string
    {
        return 'Only approved runs. A run that recalculates an approved period pays the difference, which can be negative. Commission is on taxable value, without GST.';
    }

    public function columns(): array
    {
        return [
            new C('approved_on', 'Approved', C::DATE), new C('run_number', 'Run'), new C('period', 'Period'), new C('person', 'Salesperson'), new C('base', 'Sales counted', C::MONEY),
            new C('commission', 'Commission', C::MONEY), new C('before', 'Approved before', C::MONEY), new C('payable', 'This run pays', C::MONEY),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $service = app(CommissionRunService::class);
        $all = $user->can('commission.view_all');
        $query = CommissionRun::query()->where('approval_status', 'approved')->orderBy('approved_at')->orderBy('id');
        $this->between($query, 'approved_at', $input, true);

        $rows = collect();

        foreach ($query->get() as $run) {
            $shares = collect($service->people($run))->filter(fn (array $s) => $all || $s['user_id'] === (int) $user->getKey());
            $names = User::query()->whereIn('id', $shares->pluck('user_id')->all())->pluck('name', 'id');

            foreach ($shares as $s) {
                $rows->push($this->asRow([
                    'approved_on' => $run->approved_at?->toDateString(), 'run_number' => $run->run_number, 'period' => $run->period_from->format('d-m-Y').' – '.$run->period_to->format('d-m-Y'),
                    'person' => $names[$s['user_id']] ?? 'A former user', 'base' => $s['base'], 'commission' => $s['commission'], 'before' => $s['before'], 'payable' => $s['payable'],
                ]));
            }
        }

        return $rows;
    }
}
