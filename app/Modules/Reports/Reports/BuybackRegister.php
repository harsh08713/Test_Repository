<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\InstalledBase\Models\UpgradeOfferBuyback;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Eloquent\Builder;

/** Every old machine offered a buyback on an upgrade offer of the person's branches: the value suggested and the value offered, why when more, the offer's answer and the collection. */
final class BuybackRegister extends Report
{
    public function key(): string
    {
        return 'buybacks';
    }

    public function title(): string
    {
        return 'Buyback register';
    }

    public function description(): string
    {
        return 'Old machines taken (or offered to be taken) back against new ones: the customer, the machine, its age and condition, the suggested and the offered value, the reason when more was offered, where the offer stands and when the machine was collected.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function permission(): string
    {
        return 'upgrade_offer.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Offer date';
    }

    public function choiceLabel(): string
    {
        return 'Offer';
    }

    public function choices(): array
    {
        return UpgradeOffer::STAGES;
    }

    public function note(): string
    {
        return 'Only accepted offers become money; the suggestion is worked out from age and condition (company settings) when the offer was saved.';
    }

    public function columns(): array
    {
        return [
            new C('offer_number', 'Offer'), new C('offer_date', 'Date', C::DATE), new C('branch', 'Branch'), new C('customer_name', 'Customer'), new C('description', 'Machine'),
            new C('age_years', 'Age (years)', C::NUMBER), new C('condition_label', 'Condition'), new C('suggested_value', 'Suggested (₹)', C::MONEY),
            new C('buyback_value', 'Offered (₹)', C::MONEY), new C('value_reason', 'Why more'), new C('stage_label', 'Offer'), new C('picked_up_on', 'Collected', C::DATE),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        $query = UpgradeOffer::query()
            ->join('upgrade_offer_buybacks as b', 'b.upgrade_offer_id', '=', 'upgrade_offers.id')
            ->leftJoin('locations', 'locations.id', '=', 'upgrade_offers.location_id')
            ->select([
                'upgrade_offers.id', 'upgrade_offers.offer_number', 'upgrade_offers.offer_date', 'upgrade_offers.customer_name', 'upgrade_offers.stage', 'b.description',
                'b.age_years', 'b.condition', 'b.suggested_value', 'b.buyback_value', 'b.value_reason', 'b.picked_up_on', 'b.line_no', 'locations.name as branch',
            ]);

        $this->between($query, 'upgrade_offers.offer_date', $input);
        $input->branch === null || $query->where('upgrade_offers.location_id', $input->branch);
        $input->choice === null || $query->where('upgrade_offers.stage', $input->choice);

        return $query->orderByDesc('upgrade_offers.offer_date')->orderByDesc('upgrade_offers.id')->orderBy('b.line_no');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);
        $out['condition_label'] = UpgradeOfferBuyback::CONDITIONS[(string) data_get($row, 'condition')] ?? '';
        $out['stage_label'] = UpgradeOffer::STAGES[(string) data_get($row, 'stage')] ?? '';

        return $out;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->totals($this->query($input, $user), "count(*) as machines, sum(case when upgrade_offers.stage = 'accepted' then b.buyback_value else 0 end) as accepted,
            sum(case when upgrade_offers.stage = 'accepted' and b.picked_up_on is null then 1 else 0 end) as to_collect");

        return [
            'Machines offered' => number_format((int) ($rows->machines ?? 0)),
            'Accepted buyback' => '₹ '.number_format((float) ($rows->accepted ?? 0), 2),
            'Still to collect' => number_format((int) ($rows->to_collect ?? 0)),
        ];
    }
}
