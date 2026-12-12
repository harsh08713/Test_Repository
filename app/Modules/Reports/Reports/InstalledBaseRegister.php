<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** The machines at customers' sites of the branches the person works in (the list's own reach): what, where, how old, the warranty and the contract, and the state. */
final class InstalledBaseRegister extends Report
{
    public function key(): string
    {
        return 'installed-base';
    }

    public function title(): string
    {
        return 'Installed base';
    }

    public function description(): string
    {
        return 'Every machine at a customer’s site — ours and other makes — with its serial number, installation date and age, warranty and AMC / CMC, and where it stands: the old clients to approach for a new machine.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function permission(): string
    {
        return 'installed_machine.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Installed on';
    }

    public function choiceLabel(): string
    {
        return 'State';
    }

    public function choices(): array
    {
        return InstalledMachine::STATES;
    }

    public function note(): string
    {
        return 'Age is worked out to today. “Cover until” is the later of the warranty and the contract.';
    }

    public function columns(): array
    {
        return [
            new C('customer', 'Customer'), new C('description', 'Machine'), new C('make_model', 'Make / model'), new C('serial_no', 'Serial'), new C('ours', 'Ours'),
            new C('department', 'Where'), new C('branch', 'Branch'), new C('installed_on', 'Installed', C::DATE), new C('age', 'Age (years)', C::NUMBER),
            new C('purchase_value', 'Price paid (₹)', C::MONEY), new C('warranty_until', 'Warranty until', C::DATE), new C('cover', 'Contract'), new C('state_label', 'State'),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        $query = InstalledMachine::query()
            ->leftJoin('ledgers', 'ledgers.id', '=', 'installed_machines.customer_ledger_id')
            ->leftJoin('locations', 'locations.id', '=', 'installed_machines.location_id')
            ->select([
                'installed_machines.id', 'installed_machines.description', 'installed_machines.make', 'installed_machines.model', 'installed_machines.serial_no',
                'installed_machines.supplied_by_us', 'installed_machines.department', 'installed_machines.installed_on', 'installed_machines.purchase_value',
                'installed_machines.warranty_until', 'installed_machines.cover_kind', 'installed_machines.cover_until', 'installed_machines.state',
                'ledgers.name as customer', 'locations.name as branch',
            ]);

        $this->between($query, 'installed_machines.installed_on', $input);
        $input->branch === null || $query->where('installed_machines.location_id', $input->branch);
        $input->choice === null || $query->where('installed_machines.state', $input->choice);

        return $query->orderBy('ledgers.name')->orderBy('installed_machines.installed_on')->orderBy('installed_machines.id');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);
        $out['make_model'] = trim(((string) data_get($row, 'make')).' '.((string) data_get($row, 'model')));
        $out['ours'] = data_get($row, 'supplied_by_us') ? 'Yes' : 'No';
        $installed = data_get($row, 'installed_on');
        $out['age'] = $installed === null ? '' : bcdiv((string) max(0, (int) Carbon::parse($installed)->diffInDays(now(), false)), '365.25', 1);
        $kind = (string) data_get($row, 'cover_kind');
        $until = data_get($row, 'cover_until');
        $out['cover'] = $kind === 'none' ? '' : strtoupper($kind).($until ? ' until '.Carbon::parse($until)->format('d-m-Y') : '');
        $out['state_label'] = InstalledMachine::STATES[(string) data_get($row, 'state')] ?? '';

        return $out;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->totals($this->query($input, $user), "count(*) as machines, sum(case when installed_machines.state in ('in_use', 'not_working') then 1 else 0 end) as in_service");

        return ['Machines' => number_format((int) ($rows->machines ?? 0)), 'In service' => number_format((int) ($rows->in_service ?? 0))];
    }
}
