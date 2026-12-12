<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Tenders\Enums\TenderStage;
use App\Modules\Tenders\Models\Tender;
use Illuminate\Database\Eloquent\Builder;

/** Earnest money of the tenders of the person's branches: how much, how it was given, when, where the tender stands and whether it has come back. */
final class TenderEmdRegister extends Report
{
    public function key(): string
    {
        return 'tender-emd';
    }

    public function title(): string
    {
        return 'Tender EMD register';
    }

    public function description(): string
    {
        return 'The earnest money (EMD) of every tender that asked for it: paid when and how, the tender’s result, and whether it is still with the buyer, refunded or forfeited.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function permission(): string
    {
        return 'tender.view';
    }

    public function filters(): array
    {
        return ['branch', 'choice'];
    }

    public function choiceLabel(): string
    {
        return 'EMD';
    }

    public function choices(): array
    {
        return array_diff_key(Tender::EMD_STATES, ['none' => true]);
    }

    public function note(): string
    {
        return '“Paid, with the buyer” is money the company is waiting to get back; once the tender’s result is known it should be claimed. Exempt tenders (MSE / start-up) are listed with no money out.';
    }

    public function columns(): array
    {
        return [
            new C('tender_number', 'Tender'), new C('branch', 'Branch'), new C('buyer_name', 'Buyer'), new C('emd_amount', 'EMD (₹)', C::MONEY), new C('mode_label', 'Given as'),
            new C('emd_reference', 'Reference'), new C('emd_paid_on', 'Paid on', C::DATE), new C('emd_valid_until', 'BG valid till', C::DATE), new C('stage_label', 'Tender'),
            new C('emd_label', 'EMD'), new C('emd_closed_on', 'Back / forfeited on', C::DATE),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        $query = Tender::query()
            ->leftJoin('locations', 'locations.id', '=', 'tenders.location_id')
            ->where('tenders.emd_state', '!=', 'none')
            ->select([
                'tenders.id', 'tenders.tender_number', 'tenders.buyer_name', 'tenders.emd_amount', 'tenders.emd_mode', 'tenders.emd_reference', 'tenders.emd_paid_on',
                'tenders.emd_valid_until', 'tenders.stage', 'tenders.emd_state', 'tenders.emd_closed_on', 'locations.name as branch',
            ]);

        $input->branch === null || $query->where('tenders.location_id', $input->branch);
        $input->choice === null || $query->where('tenders.emd_state', $input->choice);

        return $query->orderByRaw("tenders.emd_state = 'paid' desc")->orderByDesc('tenders.emd_paid_on')->orderByDesc('tenders.id');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);
        $out['mode_label'] = Tender::EMD_MODES[(string) data_get($row, 'emd_mode')] ?? '';
        $out['stage_label'] = TenderStage::tryFrom((string) $row->getRawOriginal('stage'))?->label() ?? '';
        $out['emd_label'] = Tender::EMD_STATES[(string) data_get($row, 'emd_state')] ?? '';

        return $out;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->totals($this->query($input, $user), "sum(case when tenders.emd_state = 'paid' then tenders.emd_amount else 0 end) as out_value,
            sum(case when tenders.emd_state = 'paid' then 1 else 0 end) as out_count, sum(case when tenders.emd_state = 'forfeited' then tenders.emd_amount else 0 end) as lost_value");

        return [
            'With buyers' => '₹ '.number_format((float) ($rows->out_value ?? 0), 2).' ('.number_format((int) ($rows->out_count ?? 0)).')',
            'Forfeited' => '₹ '.number_format((float) ($rows->lost_value ?? 0), 2),
        ];
    }
}
