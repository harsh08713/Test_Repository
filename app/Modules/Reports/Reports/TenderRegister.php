<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Tenders\Enums\TenderStage;
use App\Modules\Tenders\Models\Tender;
use Illuminate\Database\Eloquent\Builder;

/** Tenders closing in the period at the branches the person works in (the list's own reach): the buyer, government or private, our bid, where it stands, our rank, the L1 and the order won. */
final class TenderRegister extends Report
{
    public function key(): string
    {
        return 'tenders';
    }

    public function title(): string
    {
        return 'Tender register';
    }

    public function description(): string
    {
        return 'Government and private hospital tenders closing in the period: the buyer, the portal, our bid, where each stands, our rank against the L1 and the supply orders won.';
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
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Closing on';
    }

    public function choiceLabel(): string
    {
        return 'Stage';
    }

    public function choices(): array
    {
        $out = [];

        foreach (TenderStage::cases() as $stage) {
            $out[$stage->value] = $stage->label();
        }

        return $out;
    }

    public function note(): string
    {
        return 'Bid values include GST. Win rate counts tenders won, lost or disqualified; dropped and cancelled tenders are not a contest and are left out. An order value is what the supply order says.';
    }

    public function columns(): array
    {
        return [
            new C('tender_number', 'Tender'), new C('due_at', 'Closes', C::DATE), new C('branch', 'Branch'), new C('buyer_name', 'Buyer'), new C('sector', 'Sector'),
            new C('portal_label', 'Portal'), new C('reference_no', 'Portal no.'), new C('title', 'For'), new C('bid_total', 'Our bid (₹)', C::MONEY),
            new C('stage_label', 'Stage'), new C('our_rank', 'Our rank', C::NUMBER), new C('l1_bidder', 'L1 bidder'), new C('l1_value', 'L1 (₹)', C::MONEY),
            new C('award_value', 'Order won (₹)', C::MONEY), new C('owner', 'Handled by'),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        $query = Tender::query()
            ->leftJoin('locations', 'locations.id', '=', 'tenders.location_id')
            ->leftJoin('users as owner', 'owner.id', '=', 'tenders.owner_id')
            ->select([
                'tenders.id', 'tenders.tender_number', 'tenders.due_at', 'tenders.buyer_name', 'tenders.buyer_type', 'tenders.portal', 'tenders.reference_no', 'tenders.title',
                'tenders.bid_total', 'tenders.stage', 'tenders.our_rank', 'tenders.l1_bidder', 'tenders.l1_value', 'tenders.award_value', 'locations.name as branch', 'owner.name as owner',
            ]);

        $this->between($query, 'tenders.due_at', $input, isDateTime: true);
        $input->branch === null || $query->where('tenders.location_id', $input->branch);
        $input->choice === null || $query->where('tenders.stage', $input->choice);

        return $query->orderByDesc('tenders.due_at')->orderByDesc('tenders.id');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);
        $out['sector'] = in_array((string) data_get($row, 'buyer_type'), Tender::GOVERNMENT, true) ? 'Government' : 'Private';
        $out['portal_label'] = Tender::PORTALS[(string) data_get($row, 'portal')] ?? '';
        $out['stage_label'] = TenderStage::tryFrom((string) $row->getRawOriginal('stage'))?->label() ?? '';

        return $out;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->totals($this->query($input, $user), "count(*) as tenders, sum(case when tenders.stage = 'won' then 1 else 0 end) as won,
            sum(case when tenders.stage in ('won', 'lost', 'disqualified') then 1 else 0 end) as decided, sum(case when tenders.stage = 'won' then tenders.award_value else 0 end) as won_value");
        $decided = (int) ($rows->decided ?? 0);

        return [
            'Tenders' => number_format((int) ($rows->tenders ?? 0)),
            'Won' => number_format((int) ($rows->won ?? 0)),
            'Win rate' => $decided === 0 ? '—' : number_format(100 * (int) ($rows->won ?? 0) / $decided, 1).' %',
            'Orders won' => '₹ '.number_format((float) ($rows->won_value ?? 0), 2),
        ];
    }
}
