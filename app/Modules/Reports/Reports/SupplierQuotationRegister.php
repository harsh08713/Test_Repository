<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Services\RfqComparison;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every price quoted on requests for quotation made in the period, at the branches the person works in (the list's own reach): one row per line and supplier, with
 * what was chosen. The lowest valid price is the one **kept on the line when it was decided** (RfqComparison worked it out then), so the report does not re-judge a
 * decision after a quotation expired.
 */
final class SupplierQuotationRegister extends Report
{
    public function key(): string
    {
        return 'supplier-quotations';
    }

    public function title(): string
    {
        return 'Supplier quotations and choices';
    }

    public function description(): string
    {
        return 'What each supplier quoted for each line of a request for quotation, the amount, the lead time, which supplier was chosen and why when it was not the lowest valid price.';
    }

    public function group(): string
    {
        return 'Procurement';
    }

    public function permission(): string
    {
        return 'rfq.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Request made on';
    }

    public function choiceLabel(): string
    {
        return 'State';
    }

    public function choices(): array
    {
        return Rfq::STATES;
    }

    public function note(): string
    {
        return 'Prices are per unit of the line, before GST. “Lowest at the decision” is the lowest valid price when the supplier was chosen; it is blank for a line not decided.';
    }

    public function columns(): array
    {
        return [
            new C('rfq_number', 'Request'), new C('rfq_date', 'Made', C::DATE), new C('branch', 'Branch'), new C('item_name', 'Item'),
            new C('quantity', 'Quantity', C::NUMBER), new C('unit_code', 'Unit'), new C('supplier_name', 'Supplier'), new C('rate', 'Price (₹/unit)', C::NUMBER),
            new C('amount', 'Amount (₹)', C::MONEY), new C('lead_time_days', 'Lead time (days)', C::NUMBER), new C('chosen_label', 'Chosen'),
            new C('lowest_rate', 'Lowest at the decision (₹/unit)', C::NUMBER), new C('award_reason', 'Why not the lowest'), new C('state_label', 'State'),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        $query = Rfq::query()
            ->join('rfq_items as i', 'i.rfq_id', '=', 'rfqs.id')
            ->join('rfq_quote_lines as q', 'q.rfq_item_id', '=', 'i.id')
            ->join('rfq_suppliers as s', 's.id', '=', 'q.rfq_supplier_id')
            ->leftJoin('units', 'units.id', '=', 'i.unit_id')
            ->leftJoin('locations', 'locations.id', '=', 'rfqs.location_id')
            ->whereNull('i.deleted_at')->whereNull('q.deleted_at')->whereNull('s.deleted_at')->where('s.state', 'quoted')
            ->select([
                'rfqs.id', 'rfqs.rfq_number', 'rfqs.rfq_date', 'rfqs.state', 'i.line_no', 'i.item_name', 'i.quantity', 'i.awarded_rfq_supplier_id', 'i.lowest_rate', 'i.award_reason',
                's.id as supplier_row', 's.supplier_name', 'q.id as quote_row', 'q.rate', 'q.lead_time_days', 'units.code as unit_code', 'locations.name as branch',
            ]);

        $this->between($query, 'rfqs.rfq_date', $input);
        $input->branch === null || $query->where('rfqs.location_id', $input->branch);
        $input->choice === null || $query->where('rfqs.state', $input->choice);

        return $query->orderByDesc('rfqs.rfq_date')->orderByDesc('rfqs.id')->orderBy('i.line_no')->orderBy('s.id')->orderBy('q.id');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);
        $chosen = data_get($row, 'awarded_rfq_supplier_id');
        $isChosen = $chosen !== null && (int) $chosen === (int) data_get($row, 'supplier_row');
        $trim = fn ($v) => $v === null ? null : (rtrim(rtrim((string) $v, '0'), '.') ?: '0');

        $out['quantity'] = $trim(data_get($row, 'quantity'));
        $out['rate'] = $trim(data_get($row, 'rate'));
        $out['amount'] = RfqComparison::amount((string) data_get($row, 'quantity'), (string) data_get($row, 'rate'));   // the comparison's own rounding
        $out['chosen_label'] = $chosen === null ? '' : ($isChosen ? 'Yes' : 'No');
        $out['lowest_rate'] = $isChosen ? $trim(data_get($row, 'lowest_rate')) : null;
        $out['award_reason'] = $isChosen ? data_get($row, 'award_reason') : null;
        $out['state_label'] = Rfq::STATES[(string) data_get($row, 'state')] ?? '';

        return $out;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->totals($this->query($input, $user), 'count(distinct rfqs.id) as requests, count(distinct case when i.awarded_rfq_supplier_id is not null then i.id end) as decided, count(distinct case when i.awarded_rate > i.lowest_rate then i.id end) as above');

        return [
            'Requests' => number_format((int) ($rows->requests ?? 0)),
            'Lines decided' => number_format((int) ($rows->decided ?? 0)),
            'Chosen above the lowest' => number_format((int) ($rows->above ?? 0)),
        ];
    }
}
