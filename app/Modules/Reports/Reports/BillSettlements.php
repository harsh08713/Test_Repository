<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Models\BillAllocation;
use App\Modules\Reports\Reports\Concerns\ReadsOutstanding;
use App\Modules\Reports\Support\ReportColumn;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Payment history (A2): what was set against which bill in the period — from which receipt, payment or credit note, how (named on the voucher, oldest first,
 * set against later, credit note) and undone ones with their reason. Read from `bill_allocations`, at the person's branches.
 */
final class BillSettlements extends Report
{
    use ReadsOutstanding;

    public function key(): string
    {
        return 'bill-settlements';
    }

    public function title(): string
    {
        return 'Payment history (bill settlements)';
    }

    public function description(): string
    {
        return 'What was received or paid against which bill in the period: the voucher or credit note, how it was set, by whom — undone ones with their reason.';
    }

    public function group(): string
    {
        return 'Accounts';
    }

    public function permission(): string
    {
        return 'outstanding.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'choice'];
    }

    public function choiceLabel(): string
    {
        return 'Side';
    }

    public function choices(): array
    {
        return $this->sideChoices();
    }

    public function defaultChoice(): string
    {
        return Bill::RECEIVABLE;
    }

    public function note(): string
    {
        return 'Dated by the day the money was set against the bill (for a receipt or payment, its voucher date). An undoing is a negative line; the books do not change.';
    }

    public function columns(): array
    {
        return [
            new ReportColumn('allocated_on', 'On', ReportColumn::DATE),
            new ReportColumn('party', 'Party'),
            new ReportColumn('bill_number', 'Bill'),
            new ReportColumn('bill_due', 'Bill due', ReportColumn::DATE),
            new ReportColumn('source_number', 'From'),
            new ReportColumn('how', 'How'),
            new ReportColumn('amount', 'Amount', ReportColumn::MONEY),
            new ReportColumn('branch', 'Branch'),
            new ReportColumn('done_by', 'By'),
            new ReportColumn('reason', 'Reason'),
        ];
    }

    public function query(ReportInput $input, User $user): QueryBuilder
    {
        [$companyId, $reach] = $this->reach($user);
        $how = collect(['named', 'oldest', 'settled', 'credit_note', 'undone'])
            ->map(fn (string $k) => "WHEN '{$k}' THEN ".DB::getPdo()->quote(BillAllocation::labelFor($k)))->implode(' ');

        return DB::table('bill_allocations as a')
            ->join('bills as b', 'b.id', '=', 'a.bill_id')
            ->join('ledgers as l', 'l.id', '=', 'b.ledger_id')
            ->leftJoin('locations as loc', 'loc.id', '=', 'b.location_id')
            ->leftJoin('voucher_lines as vl', 'vl.id', '=', 'a.voucher_line_id')
            ->leftJoin('vouchers as v', 'v.id', '=', 'vl.voucher_id')
            ->leftJoin('sales_returns as r', 'r.id', '=', 'a.sales_return_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.created_by')
            ->where('a.company_id', $companyId)->where('b.side', $this->sideFor($input, $user))
            ->when($reach !== null, fn (QueryBuilder $q) => $q->whereIn('b.location_id', $reach === [] ? [0] : $reach))
            ->when($input->branch !== null, fn (QueryBuilder $q) => $q->where('b.location_id', $input->branch))
            ->when($input->from !== null, fn (QueryBuilder $q) => $q->where('a.allocated_on', '>=', $input->from))
            ->when($input->to !== null, fn (QueryBuilder $q) => $q->where('a.allocated_on', '<=', $input->to))
            ->select('a.id', 'a.allocated_on', 'l.name as party', 'b.bill_number', 'b.due_date as bill_due', 'a.amount', 'loc.name as branch', 'u.name as done_by', 'a.reason')
            ->selectRaw('COALESCE(v.voucher_number, r.return_number) AS source_number')
            ->selectRaw("CASE a.kind {$how} ELSE a.kind END AS how")
            ->orderBy('a.allocated_on')->orderBy('a.id');
    }
}
