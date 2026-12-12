<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Eloquent\Builder;

/** Purchase returns dated in the period at the branches the person works in (the list's own reach), line by line: what went back, why, its value and where it stands. */
final class PurchaseReturnRegister extends Report
{
    public const STATUSES = ['draft' => 'Draft', 'pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Sent back'];

    public function key(): string
    {
        return 'purchase-returns';
    }

    public function title(): string
    {
        return 'Purchase returns and debit notes';
    }

    public function description(): string
    {
        return 'Goods sent back to suppliers in the period, line by line: the supplier, the receipt, the item, from stock or rejected at the receipt, the quantity and the value debited.';
    }

    public function group(): string
    {
        return 'Procurement';
    }

    public function permission(): string
    {
        return 'purchase_return.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Returned on';
    }

    public function choiceLabel(): string
    {
        return 'Status';
    }

    public function choices(): array
    {
        return self::STATUSES;
    }

    public function note(): string
    {
        return 'Values are the receipt’s own cost, before GST. Only approved returns count as debited; goods from stock leave it when the return is approved.';
    }

    public function columns(): array
    {
        return [
            new C('return_number', 'Return'), new C('return_date', 'Date', C::DATE), new C('branch', 'Branch'), new C('supplier_name', 'Supplier'), new C('grn_number', 'Receipt'),
            new C('item_name', 'Item'), new C('kind_label', 'Goes back'), new C('quantity', 'Quantity', C::NUMBER), new C('unit_code', 'Unit'),
            new C('amount', 'Debit (₹)', C::MONEY), new C('status_label', 'Status'), new C('reason', 'Reason'),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        $query = PurchaseReturn::query()
            ->join('purchase_return_items as l', 'l.purchase_return_id', '=', 'purchase_returns.id')
            ->leftJoin('grns', 'grns.id', '=', 'purchase_returns.grn_id')
            ->leftJoin('units', 'units.id', '=', 'l.unit_id')
            ->leftJoin('locations', 'locations.id', '=', 'purchase_returns.location_id')
            ->select([
                'purchase_returns.id', 'purchase_returns.return_number', 'purchase_returns.return_date', 'purchase_returns.supplier_name', 'purchase_returns.approval_status',
                'purchase_returns.reason', 'grns.grn_number', 'l.item_name', 'l.kind', 'l.quantity', 'l.amount', 'l.line_no', 'units.code as unit_code', 'locations.name as branch',
            ]);

        $this->between($query, 'purchase_returns.return_date', $input);
        $input->branch === null || $query->where('purchase_returns.location_id', $input->branch);
        $input->choice === null || $query->where('purchase_returns.approval_status', $input->choice);

        return $query->orderByDesc('purchase_returns.return_date')->orderByDesc('purchase_returns.id')->orderBy('l.line_no');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);
        $out['kind_label'] = data_get($row, 'kind') === 'accepted' ? 'From stock' : 'Rejected at receipt';
        $out['status_label'] = self::STATUSES[(string) $row->getRawOriginal('approval_status')] ?? '';
        $out['quantity'] = rtrim(rtrim((string) data_get($row, 'quantity'), '0'), '.') ?: '0';

        return $out;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->totals($this->query($input, $user), "count(distinct purchase_returns.id) as returns, sum(case when purchase_returns.approval_status = 'approved' then l.amount else 0 end) as debited");

        return [
            'Returns' => number_format((int) ($rows->returns ?? 0)),
            'Debited (approved)' => '₹ '.number_format((float) ($rows->debited ?? 0), 2),
        ];
    }
}
