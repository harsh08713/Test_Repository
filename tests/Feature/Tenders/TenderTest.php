<?php

use App\Modules\Analytics\Services\TodayBoard;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Tenders\Enums\TenderStage;
use App\Modules\Tenders\Http\Livewire\TenderForm;
use App\Modules\Tenders\Http\Livewire\TenderList;
use App\Modules\Tenders\Http\Livewire\TenderShow;
use App\Modules\Tenders\Models\Tender;
use App\Modules\Tenders\Models\TenderItem;
use App\Modules\Tenders\Models\TenderStageEntry;
use App\Modules\Tenders\Services\TenderFigures;
use App\Modules\Tenders\Services\TenderService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Tenders (HC1). Hand-calculated: 2 patient monitors at ₹4,50,000 (GST 12 %) and 3 OT lights at ₹1,25,000.50 (GST 18 %), bid from Ahmedabad.
 * To a Gujarat hospital (intra-state): 9,00,000 + 54,000 + 54,000 and 3,75,001.50 + 33,750.14 + 33,750.14 (9 % of 3,75,001.50 = 33,750.135, half up) →
 * taxable 12,75,001.50, tax 1,75,500.28, sum 14,50,501.78, bid total ₹14,50,502. To Maharashtra (IGST): 1,08,000 and 67,500.27 → tax 1,75,500.27.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 10:00:00');
    Notification::fake();

    $this->acme = makeCompany('ACME');
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state' => 'Gujarat', 'state_code' => '24']);
    $this->mum = makeLocation($this->acme, 'MUM', ['state' => 'Maharashtra', 'state_code' => '27']);

    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->mumbai = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->mum]);
    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->cell = makeUser(['Tender Executive'], [$this->acme]);

    $this->monitor = makeUsableItem($this->acme, 'Multipara Patient Monitor', ['gst_rate' => '12', 'hsn_code' => '9018']);
    $this->light = makeUsableItem($this->acme, 'LED OT Light Twin Dome', ['gst_rate' => '18', 'hsn_code' => '9405']);
    $this->hospital = makeCustomer($this->acme, 'Civil Hospital Ahmedabad');

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->svc = fn () => app(TenderService::class);
    $this->line = fn ($item, string $qty, string $rate) => ['item_id' => (string) $item->id, 'unit_id' => (string) $item->base_unit_id, 'quantity' => $qty, 'rate' => $rate, 'make_model' => 'Make X / Model Y'];
    $this->input = fn (array $over = []) => [
        'location_id' => (string) $this->ahd->id, 'portal' => 'gem', 'reference_no' => 'GEM/2026/B/1234567', 'buyer_type' => 'government_hospital',
        'buyer_name' => 'Medical Superintendent, Civil Hospital', 'place_of_supply' => '24', 'title' => 'Patient monitors and OT lights for the new OT complex',
        'due_at' => '2026-12-07T15:00', 'opens_at' => '2026-12-08T11:00', 'emd_amount' => '50000', 'emd_mode' => 'bg', 'tender_fee' => '1180',
        'items' => [($this->line)($this->monitor, '2', '450000'), ($this->line)($this->light, '3', '125000.50')], ...$over,
    ];
    $this->enter = fn (array $over = [], $by = null) => ($this->do)(fn () => ($this->svc)()->create(($this->input)($over), $by ?? $this->bde));
    $this->approve = fn (Tender $t) => approveDocument($this->acme, $t, $this->bde, $this->manager);
    $this->move = fn (Tender $t, TenderStage $to, array $in = [], $by = null) => ($this->do)(fn () => ($this->svc)()->move($t->fresh(), $to, $in, $by ?? $this->bde));
    $this->emd = fn (Tender $t, string $action, array $in = [], $by = null) => ($this->do)(fn () => ($this->svc)()->recordEmd($t->fresh(), $action, $in, $by ?? $this->accounts));
    $this->ready = function (Tender $t) {
        ($this->do)(function () use ($t) {
            foreach ($t->fresh()->checklist as $paper) {
                ($this->svc)()->tick($t->fresh(), $paper->id, true, $this->bde);
            }
        });
        ($this->emd)($t, 'paid', ['on' => '2026-12-01', 'reference' => 'BG/HDFC/7788', 'valid_until' => '2027-06-30']);
        ($this->emd)($t, 'fee', ['on' => '2026-12-01']);

        return $t->fresh();
    };
    $this->submitted = function (array $over = []) {
        $t = ($this->enter)($over);
        ($this->move)($t, TenderStage::Preparing);
        $t = ($this->ready)(($this->approve)($t->fresh()));

        return ($this->move)($t, TenderStage::Submitted, ['submitted_at' => '2026-12-01T09:45']);
    };
});

afterEach(fn () => Carbon::setTestNow());

it('enters a numbered tender priced like a quotation, with the standard papers and the EMD to pay', function () {
    $t = ($this->enter)();

    expect($t->tender_number)->toBe('TN/AHD/26-27/00001')->and($t->stage)->toBe(TenderStage::Identified)->and($t->approval_status->value)->toBe('draft')
        ->and($t->supply_type)->toBe('intra')->and((string) $t->taxable_value)->toBe('1275001.50')->and((string) $t->tax_amount)->toBe('175500.28')
        ->and((string) $t->bid_total)->toBe('1450502.00')->and($t->emd_state)->toBe('to_pay')->and($t->owner_id)->toBe($this->bde->id)
        ->and($t->checklist()->count())->toBe(count(Tender::STANDARD_CHECKLIST))
        ->and($t->items()->pluck('tax')->map(fn ($v) => (string) $v)->all())->toBe(['108000.00', '67500.28'])
        ->and(TenderStageEntry::withoutGlobalScopes(Tenancy::SCOPES)->where('tender_id', $t->id)->pluck('to_stage')->map->value->all())->toBe(['identified']);

    $inter = ($this->enter)(['place_of_supply' => '27', 'reference_no' => 'MH-1']);
    expect($inter->supply_type)->toBe('inter')->and((string) $inter->tax_amount)->toBe('175500.27')->and((string) $inter->bid_total)->toBe('1450502.00');

    $exempt = ($this->enter)(['emd_mode' => 'exempt']);
    $none = ($this->enter)(['emd_amount' => '', 'emd_mode' => 'bg']);
    expect($exempt->emd_state)->toBe('exempt')->and($none->emd_state)->toBe('none')->and($none->emd_mode)->toBeNull();
});

it('takes the place of supply from the buyer in our books when none is chosen', function () {
    $t = ($this->enter)(['buyer_ledger_id' => (string) $this->hospital->id, 'buyer_name' => '', 'place_of_supply' => '']);

    expect($t->buyer_ledger_id)->toBe($this->hospital->id)->and($t->buyer_name)->toBe('Civil Hospital Ahmedabad')->and($t->place_of_supply)->toBe('24');
});

it('refuses a tender that is not sensible', function () {
    $try = fn (array $over, $by = null) => fn () => ($this->enter)($over, $by);

    expect($try(['title' => 'x']))->toThrow(ValidationException::class)
        ->and($try(['due_at' => '2026-11-30T15:00']))->toThrow(ValidationException::class)                 // already closed
        ->and($try(['opens_at' => '2026-12-06T11:00']))->toThrow(ValidationException::class)                // opened before it closes
        ->and($try(['emd_mode' => '']))->toThrow(ValidationException::class)                                // EMD asked, not said how
        ->and($try(['place_of_supply' => '99']))->toThrow(ValidationException::class)
        ->and($try(['buyer_type' => 'alien']))->toThrow(ValidationException::class)
        ->and($try(['items' => [($this->line)($this->monitor, '1', '10'), ($this->line)($this->monitor, '2', '10')]]))->toThrow(ValidationException::class)
        ->and($try(['items' => [($this->line)($this->monitor, '1.5', '10')]]))->toThrow(ValidationException::class)
        ->and($try(['location_id' => (string) $this->mum->id]))->toThrow(ValidationException::class)        // not a branch the BDE works in
        ->and($try(['buyer_ledger_id' => '999999']))->toThrow(ValidationException::class)
        ->and(Tender::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(0);
});

it('is approved by someone else, graded by its total, and is then locked until re-opened', function () {
    $unpriced = ($this->enter)(['items' => [($this->line)($this->monitor, '2', '')]]);
    expect(fn () => ($this->do)(fn () => app(ApprovalService::class)->submit($unpriced, $this->bde)))->toThrow(ApprovalStateException::class);

    $t = ($this->approve)(($this->enter)());
    expect($t->isApproved())->toBeTrue()->and($t->approvalAmount())->toBe('1450502.00')
        ->and(fn () => ($this->do)(fn () => ($this->svc)()->update($t, ($this->input)(['title' => 'Something else entirely']), $this->bde)))->toThrow(FieldRuleException::class)
        ->and(fn () => ($this->do)(fn () => $t->fresh()->forceFill(['title' => 'Changed behind the service'])->save()))->toThrow(LogicException::class)
        ->and(fn () => ($this->do)(fn () => TenderItem::query()->where('tender_id', $t->id)->first()->forceFill(['rate' => '1'])->save()))->toThrow(LogicException::class);

    ($this->do)(fn () => ($this->svc)()->reopen($t->fresh(), 'The buyer issued a corrigendum: 3 monitors', $this->bde));
    $changed = ($this->do)(fn () => ($this->svc)()->update($t->fresh(), ($this->input)(['items' => [($this->line)($this->monitor, '3', '450000')]]), $this->bde));

    expect($changed->approval_status->value)->toBe('draft')->and((string) $changed->bid_total)->toBe('1512000.00')->and($changed->items()->count())->toBe(1);
});

it('records a submission only when the bid is approved, the papers ready, the EMD and fee paid, and never after closing', function () {
    $t = ($this->enter)();
    expect(fn () => ($this->move)($t, TenderStage::Submitted))->toThrow(FieldRuleException::class);   // identified → submitted is not a step

    ($this->move)($t, TenderStage::Preparing, ['note' => 'Go: we have the MAF from the principal']);
    expect(fn () => ($this->move)($t, TenderStage::Submitted))->toThrow(FieldRuleException::class);   // not approved

    $t = ($this->approve)($t->fresh());
    expect(fn () => ($this->move)($t, TenderStage::Submitted))->toThrow(FieldRuleException::class);   // papers missing

    ($this->do)(function () use ($t) {
        foreach ($t->fresh()->checklist as $paper) {
            ($this->svc)()->tick($t->fresh(), $paper->id, true, $this->bde);
        }
    });
    expect(fn () => ($this->move)($t, TenderStage::Submitted))->toThrow(FieldRuleException::class);   // EMD not paid

    expect(fn () => ($this->emd)($t, 'paid', ['on' => '2026-12-01', 'reference' => 'BG/1', 'valid_until' => '']))->toThrow(ValidationException::class);   // a BG needs its validity
    ($this->emd)($t, 'paid', ['on' => '2026-12-01', 'reference' => 'BG/HDFC/7788', 'valid_until' => '2027-06-30']);
    expect(fn () => ($this->move)($t, TenderStage::Submitted))->toThrow(FieldRuleException::class);   // fee not paid

    ($this->emd)($t, 'fee', ['on' => '2026-12-01']);
    Carbon::setTestNow('2026-12-08 10:00:00');
    expect(fn () => ($this->move)($t, TenderStage::Submitted, ['submitted_at' => '2026-12-07T15:30']))->toThrow(ValidationException::class);   // after closing

    $done = ($this->move)($t, TenderStage::Submitted, ['submitted_at' => '2026-12-07T14:55']);
    expect($done->stage)->toBe(TenderStage::Submitted)->and($done->submitted_at->format('Y-m-d H:i'))->toBe('2026-12-07 14:55')->and($done->emd_state)->toBe('paid');
});

it('records the price bids, then loses with a reason; the EMD comes back only after the result', function () {
    $t = ($this->submitted)();
    ($this->move)($t, TenderStage::Technical);

    expect(fn () => ($this->move)($t, TenderStage::Financial, ['our_rank' => '2']))->toThrow(ValidationException::class);   // who was L1?
    $line = TenderItem::withoutGlobalScopes(Tenancy::SCOPES)->where('tender_id', $t->id)->orderBy('line_no')->first();
    $t = ($this->move)($t, TenderStage::Financial, ['our_rank' => '2', 'l1_bidder' => 'Rival Meditech', 'l1_value' => '1390000', 'l1_rates' => [$line->id => '420000']]);

    expect($t->our_rank)->toBe(2)->and($t->l1_bidder)->toBe('Rival Meditech')->and((string) $t->l1_value)->toBe('1390000.00')
        ->and((string) $line->fresh()->l1_rate)->toBe('420000.0000')->and($line->fresh()->aboveL1Percent())->toBe('7.1');

    expect(fn () => ($this->emd)($t, 'refunded', ['on' => '2026-12-01']))->toThrow(FieldRuleException::class);   // result not known yet
    expect(fn () => ($this->move)($t, TenderStage::Lost, ['note' => '']))->toThrow(ValidationException::class);
    $t = ($this->move)($t, TenderStage::Lost, ['note' => 'L2 by 4 %: the rival quoted a lower monitor model']);

    $back = ($this->emd)($t, 'refunded', ['on' => '2026-12-01']);
    expect($back->emd_state)->toBe('refunded')->and($back->stage)->toBe(TenderStage::Lost)->and($back->close_reason)->toContain('L2 by 4 %')
        ->and(fn () => ($this->move)($back, TenderStage::Won))->toThrow(FieldRuleException::class)
        ->and(fn () => ($this->do)(fn () => $back->fresh()->forceFill(['stage' => 'won'])->save()))->toThrow(LogicException::class)
        ->and(TenderStageEntry::withoutGlobalScopes(Tenancy::SCOPES)->where('tender_id', $t->id)->pluck('to_stage')->map->value->all())
        ->toBe(['identified', 'preparing', 'submitted', 'technical', 'financial', 'lost']);
});

it('wins at L1 with the supply order, delivery date and performance guarantee', function () {
    $t = ($this->submitted)();
    $t = ($this->move)($t, TenderStage::Financial, ['our_rank' => '1']);

    expect($t->l1_bidder)->toBe($this->acme->name)->and((string) $t->l1_value)->toBe('1450502.00')
        ->and(TenderItem::withoutGlobalScopes(Tenancy::SCOPES)->where('tender_id', $t->id)->pluck('l1_rate')->map(fn ($v) => (string) $v)->all())->toBe(['450000.0000', '125000.5000']);

    $award = ['award_reference' => 'SO/CH/2026/118', 'award_date' => '2026-12-01', 'award_value' => '1450502', 'deliver_by' => '2026-12-31', 'pbg_amount' => '145050', 'pbg_valid_until' => ''];
    expect(fn () => ($this->move)($t, TenderStage::Won, $award))->toThrow(ValidationException::class)                                    // a PBG needs its validity
        ->and(fn () => ($this->move)($t, TenderStage::Won, ['deliver_by' => '2026-11-30', 'pbg_valid_until' => '2027-12-31'] + $award))->toThrow(ValidationException::class);

    $won = ($this->move)($t, TenderStage::Won, ['pbg_valid_until' => '2027-12-31'] + $award);
    expect($won->stage)->toBe(TenderStage::Won)->and($won->award_reference)->toBe('SO/CH/2026/118')->and((string) $won->award_value)->toBe('1450502.00')
        ->and($won->deliver_by->toDateString())->toBe('2026-12-31')->and((string) $won->pbg_amount)->toBe('145050.00');

    $figures = ($this->do)(function () {
        $this->actingAs($this->manager);

        return app(TenderFigures::class)->summary(now());
    });
    expect($figures['won'])->toBe(1)->and($figures['won_value'])->toBe('1450502.00')->and($figures['win_rate'])->toBe('100.0')->and($figures['fy_label'])->toBe('2026-27')
        ->and($figures['emd_count'])->toBe(1)->and($figures['emd_value'])->toBe('50000.00');
});

it('drops a tender with a reason, and an EMD never paid is no longer owed', function () {
    $t = ($this->enter)();
    $t = ($this->move)($t, TenderStage::NoBid, ['note' => 'We have no authorisation for the asked make']);

    expect($t->stage)->toBe(TenderStage::NoBid)->and($t->emd_state)->toBe('none')
        ->and(fn () => ($this->do)(fn () => ($this->svc)()->tick($t->fresh(), $t->checklist()->first()->id, true, $this->bde)))->toThrow(FieldRuleException::class);
});

it('keeps the papers and the other bidders, and nothing moves while the bid waits for approval', function () {
    $t = ($this->enter)();
    ($this->do)(fn () => ($this->svc)()->addPaper($t, 'Installation and training certificate', false, $this->bde));
    expect(fn () => ($this->do)(fn () => ($this->svc)()->addPaper($t->fresh(), 'installation and training certificate', true, $this->bde)))->toThrow(ValidationException::class)
        ->and(fn () => ($this->do)(fn () => ($this->svc)()->addBidder($t->fresh(), ['name' => 'Rival Meditech'], $this->bde)))->toThrow(FieldRuleException::class);   // not opened yet

    ($this->do)(fn () => app(ApprovalService::class)->submit($t->fresh(), $this->bde));
    expect(fn () => ($this->move)($t, TenderStage::NoBid, ['note' => 'Changed our mind']))->toThrow(FieldRuleException::class);

    $s = ($this->submitted)(['reference_no' => 'GEM/2']);
    ($this->do)(fn () => ($this->svc)()->addBidder($s, ['name' => 'Rival Meditech', 'quoted_value' => '1390000', 'rank' => '1'], $this->bde));
    expect(fn () => ($this->do)(fn () => ($this->svc)()->addBidder($s->fresh(), ['name' => 'rival meditech'], $this->bde)))->toThrow(ValidationException::class)
        ->and($s->fresh()->bidders()->count())->toBe(1)->and($t->fresh()->checklist()->count())->toBe(count(Tender::STANDARD_CHECKLIST) + 1);
});

it('shows a tender only at the branches the person works in, and only approvers decide', function () {
    $t = ($this->enter)();

    $seen = fn ($user) => ($this->do)(function () use ($user) {
        $this->actingAs($user);

        return Tender::query()->count();
    });

    expect($seen($this->bde))->toBe(1)->and($seen($this->mumbai))->toBe(0)->and($seen($this->manager))->toBe(1)
        ->and($this->bde->can('tender.approve'))->toBeFalse()->and($this->cell->can('tender.approve'))->toBeFalse()->and($this->manager->can('tender.approve'))->toBeTrue();

    Livewire::actingAs($this->mumbai)->test(TenderShow::class, ['tender' => $t->fresh()])->assertForbidden();
    Livewire::actingAs(makeUser(['CAPA Owner'], [$this->acme]))->test(TenderList::class)->assertForbidden();
});

it('lists, enters and moves tenders on screen', function () {
    $t = ($this->enter)();

    Livewire::actingAs($this->manager)->test(TenderList::class)->assertSeeHtml('wire:key="tn-'.$t->id.'"')->assertSee('Closing within 7 days');
    Livewire::actingAs($this->manager)->withQueryParams(['show' => 'won'])->test(TenderList::class)->assertDontSeeHtml('wire:key="tn-'.$t->id.'"');

    Livewire::actingAs($this->cell)->test(TenderForm::class)
        ->set('locationId', (string) $this->ahd->id)->set('title', 'Two anaesthesia workstations for the district hospital')->set('buyerName', 'District Hospital, Mehsana')
        ->set('placeOfSupply', '24')->set('dueAt', '2026-12-20T15:00')->set('rows.0.item_id', (string) $this->monitor->id)->set('rows.0.unit_id', (string) $this->monitor->base_unit_id)
        ->set('rows.0.quantity', '2')->set('rows.0.rate', '100000')
        ->assertSee('2,24,000.00')
        ->call('save')->assertHasNoErrors()->assertRedirect();

    $made = Tender::withoutGlobalScopes(Tenancy::SCOPES)->where('title', 'like', 'Two anaesthesia%')->sole();
    expect((string) $made->bid_total)->toBe('224000.00')->and($made->owner_id)->toBe($this->cell->id);

    Livewire::actingAs($this->bde)->test(TenderShow::class, ['tender' => $t->fresh()])
        ->assertSee('Start preparing the bid')->call('startMove', 'preparing')->set('step.note', 'Going for it')->call('confirmMove')->assertHasNoErrors()->assertRedirect();
    expect($t->fresh()->stage)->toBe(TenderStage::Preparing);

    Livewire::actingAs($this->bde)->test(TenderShow::class, ['tender' => $t->fresh()])
        ->call('tickPaper', $t->checklist()->first()->id)->assertHasNoErrors();
    expect($t->checklist()->whereNotNull('done_at')->count())->toBe(1);
});

it('puts bids closing within a week and EMD to claim back on the Today board, and reports them', function () {
    $soon = ($this->enter)();
    ($this->enter)(['due_at' => '2026-12-28T15:00', 'opens_at' => '', 'reference_no' => 'LATER']);
    $lost = ($this->submitted)(['reference_no' => 'GEM/3']);
    ($this->move)($lost, TenderStage::Disqualified, ['note' => 'Turnover certificate older than a year']);

    $tiles = ($this->do)(function () {
        $this->actingAs($this->accounts);

        return collect(app(TodayBoard::class)->tiles($this->accounts))->keyBy('key');
    });
    expect($tiles['tenders_due']['count'])->toBe(1)->and($tiles['emd_to_claim']['count'])->toBe(1)
        ->and($tiles['emd_to_claim']['url'])->toBe(route('tenders.index', ['show' => 'emd_claim']));

    $run = function (string $key, array $raw = []) {
        $report = app(ReportCatalog::class)->find($key);

        return ($this->do)(function () use ($report, $raw) {
            $this->actingAs($this->manager);
            $input = ReportInput::resolve($report, $raw, $this->manager);

            return [collect(iterator_to_array($report->rows($input, $this->manager), false)), $report->summary($input, $this->manager)];
        });
    };

    [$rows, $summary] = $run('tenders', ['from' => '2026-12-01', 'to' => '2026-12-31']);
    expect($rows)->toHaveCount(3)->and($rows->firstWhere('tender_number', $lost->tender_number)['stage_label'])->toBe('Disqualified')
        ->and($rows->firstWhere('tender_number', $soon->tender_number)['sector'])->toBe('Government')
        ->and($summary['Tenders'])->toBe('3')->and($summary['Win rate'])->toBe('0.0 %');

    [$emd, $emdSummary] = $run('tender-emd');
    expect($emd->pluck('emd_label')->all())->toBe(['Paid, with the buyer', 'To be paid', 'To be paid'])->and($emdSummary['With buyers'])->toBe('₹ 50,000.00 (1)');
});
