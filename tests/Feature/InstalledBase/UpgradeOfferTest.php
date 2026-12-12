<?php

use App\Modules\Analytics\Services\TodayBoard;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\CRM\Models\Lead;
use App\Modules\InstalledBase\Http\Livewire\MachineList;
use App\Modules\InstalledBase\Http\Livewire\OfferForm;
use App\Modules\InstalledBase\Http\Livewire\OfferList;
use App\Modules\InstalledBase\Http\Livewire\OfferShow;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\InstalledBase\Models\UpgradeOfferBuyback;
use App\Modules\InstalledBase\Services\BuybackValuer;
use App\Modules\InstalledBase\Services\InstalledBaseService;
use App\Modules\InstalledBase\Services\UpgradeOfferService;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\ApprovalService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Installed base, upgrade offers and buyback (HC2). Hand-calculated with the default settings (60 % in the first year, 8 points less a year, floor 5 %):
 *  - the monitor installed on 1 Dec 2021 is 5.0 years old on 2 Dec 2026 → 60 − 8 × 5 = 20 %; paid ₹80,000; condition B (80 %) → 80,000 × 20 % × 80 % = ₹12,800;
 *    not working (15 %) → ₹2,400; with no price paid, today's list rate ₹1,00,000 → ₹16,000.
 *  - the Siemens X-ray of June 2016 (10.5 years) → max(5, 60 − 80) = 5 %, but nothing to value it from: no suggestion.
 *  - 2 new monitors at the list rate ₹1,00,000, GST 12 % within Gujarat: 2,00,000 + 24,000 = ₹2,24,000; less ₹12,800 → net ₹2,11,200.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-02 10:00:00');
    Notification::fake();

    $this->acme = makeCompany('ACME');
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state' => 'Gujarat', 'state_code' => '24']);
    $this->mum = makeLocation($this->acme, 'MUM', ['state' => 'Maharashtra', 'state_code' => '27']);

    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->mumbai = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->mum]);

    $this->monitor = makeUsableItem($this->acme, 'Multipara Patient Monitor', ['gst_rate' => '12', 'hsn_code' => '9018']);
    makeStandardRate($this->acme, $this->monitor, $this->ahd, '100000');
    $this->hospital = makeCustomer($this->acme, 'City Hospital');
    $this->other = makeCustomer($this->acme, 'Lake View Clinic');

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->machine = fn (array $over = [], $by = null) => ($this->do)(fn () => app(InstalledBaseService::class)->save(null, [
        'location_id' => (string) $this->ahd->id, 'customer_ledger_id' => (string) $this->hospital->id, 'item_id' => (string) $this->monitor->id, 'description' => '',
        'serial_no' => 'MON-001', 'supplied_by_us' => true, 'department' => 'ICU', 'installed_on' => '2021-12-01', 'purchase_value' => '80000',
        'warranty_until' => '2023-11-30', 'cover_kind' => 'cmc', 'cover_until' => '2026-12-31', ...$over,
    ], $by ?? $this->bde));
    $this->old = fn () => ($this->machine)([
        'item_id' => '', 'description' => 'Portable X-ray unit', 'make' => 'Siemens', 'model' => 'Mobilett', 'serial_no' => 'X1', 'supplied_by_us' => false,
        'installed_on' => '2016-06-01', 'purchase_value' => '', 'warranty_until' => '', 'cover_kind' => 'none', 'cover_until' => '',
    ]);
    $this->input = fn (array $buybacks = [], array $over = []) => [
        'location_id' => (string) $this->ahd->id, 'customer_ledger_id' => (string) $this->hospital->id, 'valid_until' => '2026-12-31',
        'items' => [['item_id' => (string) $this->monitor->id, 'unit_id' => (string) $this->monitor->base_unit_id, 'quantity' => '2', 'rate' => '', 'rate_reason' => '']],
        'buybacks' => $buybacks, ...$over,
    ];
    $this->back = fn (InstalledMachine $m, string $condition = 'b', string $value = '', string $reason = '') => ['installed_machine_id' => (string) $m->id, 'condition' => $condition, 'buyback_value' => $value, 'value_reason' => $reason];
    $this->offer = fn (array $buybacks = [], array $over = [], $by = null) => ($this->do)(fn () => app(UpgradeOfferService::class)->create(($this->input)($buybacks, $over), $by ?? $this->bde));
    $this->svc = fn () => app(UpgradeOfferService::class);
    $this->sent = function (array $buybacks) {
        $offer = approveDocument($this->acme, ($this->offer)($buybacks), $this->bde, $this->manager);

        return ($this->do)(fn () => ($this->svc)()->send($offer, $this->bde));
    };
});

afterEach(fn () => Carbon::setTestNow());

it('suggests a buyback value from age and condition, from the price paid or else the list rate', function () {
    expect(BuybackValuer::residualPercent(0, 60, 8, 5))->toBe(60)->and(BuybackValuer::residualPercent(5, 60, 8, 5))->toBe(20)
        ->and(BuybackValuer::residualPercent(10, 60, 8, 5))->toBe(5)->and(BuybackValuer::value('80000', 20, 80))->toBe('12800.00')
        ->and(BuybackValuer::value('99999', 33, 35))->toBe('11550.00');   // 99,999 × 0.33 × 0.35 = 11,549.88 → nearest rupee

    $m = ($this->machine)();
    $noPrice = ($this->machine)(['serial_no' => 'MON-002', 'purchase_value' => '']);
    $old = ($this->old)();
    $suggest = fn ($machine, string $condition) => ($this->do)(fn () => app(BuybackValuer::class)->suggest($machine, $condition, now(), $this->ahd->id));

    expect($suggest($m, 'b')['value'])->toBe('12800.00')->and($suggest($m, 'b')['base_source'])->toBe('paid')->and($suggest($m, 'dead')['value'])->toBe('2400.00')
        ->and($suggest($noPrice, 'b')['value'])->toBe('16000.00')->and($suggest($noPrice, 'b')['base_source'])->toBe('list')
        ->and($suggest($old, 'a')['value'])->toBeNull()->and($suggest($old, 'a')['residual_percent'])->toBe(5);
});

it('keeps the installed base: one machine per serial, sensible dates, cover ending, and retiring with a note', function () {
    $m = ($this->machine)();
    $try = fn (array $over) => fn () => ($this->machine)($over);

    expect($m->description)->toBe('Multipara Patient Monitor')->and($m->state)->toBe('in_use')->and($m->ageYears(now()))->toBe('5.0')
        ->and($try([]))->toThrow(ValidationException::class)                                          // the same serial of the same product
        ->and($try(['serial_no' => 'MON-009', 'installed_on' => '2027-01-01']))->toThrow(ValidationException::class)
        ->and($try(['serial_no' => 'MON-009', 'cover_until' => '']))->toThrow(ValidationException::class)       // a CMC needs its end
        ->and($try(['serial_no' => 'MON-009', 'customer_ledger_id' => '999999']))->toThrow(ValidationException::class);

    ($this->machine)(['serial_no' => 'MON-001', 'item_id' => '', 'description' => 'Another make with the same serial', 'make' => 'Philips', 'cover_kind' => 'none', 'warranty_until' => '']);   // another make: fine

    $ending = ($this->do)(fn () => InstalledMachine::query()->coverEnding(now(), 60)->pluck('id')->all());
    expect($ending)->toBe([$m->id]);   // the CMC ends on 31 Dec

    expect(fn () => ($this->do)(fn () => app(InstalledBaseService::class)->setState($m, 'scrapped', '', null, $this->bde)))->toThrow(ValidationException::class)
        ->and(fn () => ($this->do)(fn () => app(InstalledBaseService::class)->setState($m, 'bought_back', 'x', null, $this->bde)))->toThrow(FieldRuleException::class);

    $gone = ($this->do)(fn () => app(InstalledBaseService::class)->setState($m, 'scrapped', 'Burnt in a short circuit', null, $this->bde));
    expect($gone->state)->toBe('scrapped')->and($gone->retired_on->toDateString())->toBe('2026-12-02')
        ->and(fn () => ($this->do)(fn () => app(InstalledBaseService::class)->setState($gone, 'in_use', '', null, $this->bde)))->toThrow(FieldRuleException::class);
});

it('prices an offer from the rate master, values the buyback and works out the net payable', function () {
    $m = ($this->machine)();
    $offer = ($this->offer)([($this->back)($m)]);
    $buyback = UpgradeOfferBuyback::withoutGlobalScopes(Tenancy::SCOPES)->where('upgrade_offer_id', $offer->id)->sole();

    expect($offer->offer_number)->toBe('UO/AHD/26-27/00001')->and($offer->stage)->toBe('open')->and($offer->approval_status->value)->toBe('draft')
        ->and((string) $offer->grand_total)->toBe('224000.00')->and((string) $offer->buyback_total)->toBe('12800.00')->and((string) $offer->net_payable)->toBe('211200.00')
        ->and($offer->approvalAmount())->toBe('12800.00')->and((string) $buyback->suggested_value)->toBe('12800.00')->and((string) $buyback->age_years)->toBe('5.0')
        ->and($buyback->live_flag)->toBe(1)->and($buyback->description)->toContain('s/n MON-001');
});

it('asks why for a special rate or a buyback above the suggestion, and refuses what does not add up', function () {
    $m = ($this->machine)();
    $old = ($this->old)();
    $special = fn (string $rate, string $reason) => ['items' => [['item_id' => (string) $this->monitor->id, 'unit_id' => (string) $this->monitor->base_unit_id, 'quantity' => '2', 'rate' => $rate, 'rate_reason' => $reason]]];

    expect(fn () => ($this->offer)([], $special('95000', 'Hospital chain discount')))->toThrow(ValidationException::class)        // a BDE may not override
        ->and(fn () => ($this->offer)([], $special('95000', ''), $this->manager))->toThrow(ValidationException::class)             // nor anyone without a reason
        ->and(fn () => ($this->offer)([($this->back)($m, 'b', '20000')]))->toThrow(ValidationException::class)                     // above the suggestion, no reason
        ->and(fn () => ($this->offer)([($this->back)($old, 'a')]))->toThrow(ValidationException::class)                            // nothing to suggest from: type a value
        ->and(fn () => ($this->offer)([($this->back)($m, 'b', '300000', 'The hospital insists on its price')]))->toThrow(ValidationException::class)   // more than the new machines
        ->and(fn () => ($this->offer)([($this->back)($m)], ['customer_ledger_id' => (string) $this->other->id]))->toThrow(ValidationException::class)  // not this customer's machine
        ->and(UpgradeOffer::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(0);

    $offer = ($this->offer)([($this->back)($m, 'b', '15000', 'Matches the competitor’s exchange offer'), ($this->back)($old, 'c', '5000', 'Scrap value of the tube and the stand')], $special('95000', 'Chain discount agreed with the purchase head'), $this->manager);
    $line = $offer->items()->sole();

    expect((string) $line->list_rate)->toBe('100000.0000')->and((string) $line->rate)->toBe('95000.0000')->and($line->isOverridden())->toBeTrue()
        ->and((string) $offer->grand_total)->toBe('212800.00')->and((string) $offer->buyback_total)->toBe('20000.00')->and((string) $offer->net_payable)->toBe('192800.00')
        ->and(fn () => ($this->offer)([($this->back)($m)]))->toThrow(ValidationException::class);   // the monitor is on a live offer already
});

it('is approved by someone else and then locked; only an approved offer is sent', function () {
    $m = ($this->machine)();
    $offer = ($this->offer)([($this->back)($m)]);

    expect(fn () => ($this->do)(fn () => ($this->svc)()->send($offer, $this->bde)))->toThrow(FieldRuleException::class);

    ($this->do)(fn () => app(ApprovalService::class)->submit($offer->fresh(), $this->bde));
    expect(fn () => ($this->do)(fn () => ($this->svc)()->update($offer->fresh(), ($this->input)([]), $this->bde)))->toThrow(FieldRuleException::class)
        ->and(fn () => ($this->do)(fn () => $offer->fresh()->forceFill(['net_payable' => '1'])->save()))->toThrow(LogicException::class)
        ->and(fn () => ($this->do)(fn () => ($this->svc)()->cancel($offer->fresh(), 'Changed our mind', $this->bde)))->toThrow(FieldRuleException::class)
        ->and(fn () => ($this->do)(fn () => app(ApprovalService::class)->approve($offer->fresh(), $this->bde)))->toThrow(Exception::class);   // never one's own

    ($this->do)(fn () => app(ApprovalService::class)->approve($offer->fresh(), $this->manager));
    $sent = ($this->do)(fn () => ($this->svc)()->send($offer->fresh(), $this->bde));
    expect($sent->stage)->toBe('sent')->and($sent->sent_at)->not->toBeNull();

    expect(fn () => ($this->offer)([], ['valid_until' => '2026-12-01']))->toThrow(ValidationException::class);   // an offer that has already run out cannot be made
});

it('is accepted, puts the enquiry in the pipeline, and the old machine is collected as bought back', function () {
    $m = ($this->machine)();
    $offer = ($this->sent)([($this->back)($m)]);

    $accepted = ($this->do)(fn () => ($this->svc)()->accept($offer, 'Purchase committee agreed', $this->bde));
    $withLead = ($this->do)(fn () => ($this->svc)()->makeEnquiry($accepted, $this->bde));
    $lead = Lead::withoutGlobalScopes(Tenancy::SCOPES)->findOrFail($withLead->lead_id);

    expect($accepted->stage)->toBe('accepted')->and($lead->customer_ledger_id)->toBe($this->hospital->id)->and($lead->isExisting())->toBeTrue()
        ->and((string) $lead->interests()->sole()->expected_rate)->toBe('100000.00')
        ->and(fn () => ($this->do)(fn () => ($this->svc)()->makeEnquiry($withLead, $this->bde)))->toThrow(FieldRuleException::class);   // once

    $toCollect = fn () => ($this->do)(fn () => UpgradeOffer::query()->toCollect()->count());
    expect($toCollect())->toBe(1);

    $buyback = UpgradeOfferBuyback::withoutGlobalScopes(Tenancy::SCOPES)->where('upgrade_offer_id', $offer->id)->sole();
    expect(fn () => ($this->do)(fn () => ($this->svc)()->collect($accepted, $buyback->id, '2026-12-01', '', $this->bde)))->toThrow(ValidationException::class);   // before it was accepted

    ($this->do)(fn () => ($this->svc)()->collect($accepted, $buyback->id, '', 'Picked up with the installation van', $this->bde));
    expect($m->fresh()->state)->toBe('bought_back')->and($m->fresh()->retired_note)->toContain($offer->offer_number)
        ->and($buyback->fresh()->picked_up_on->toDateString())->toBe('2026-12-02')->and($buyback->fresh()->live_flag)->toBeNull()->and($toCollect())->toBe(0)
        ->and(fn () => ($this->do)(fn () => ($this->svc)()->collect($accepted, $buyback->id, '', '', $this->bde)))->toThrow(FieldRuleException::class);
});

it('frees the machines when declined, cancelled or expired', function () {
    $m = ($this->machine)();
    $offer = ($this->sent)([($this->back)($m)]);

    expect(fn () => ($this->do)(fn () => ($this->svc)()->decline($offer, '', $this->bde)))->toThrow(ValidationException::class);
    ($this->do)(fn () => ($this->svc)()->decline($offer, 'Budget moved to next year', $this->bde));

    $again = ($this->sent)([($this->back)($m)]);   // the machine is free again
    Carbon::setTestNow('2027-01-02 09:00:00');
    expect(($this->do)(fn () => ($this->svc)()->expireDue()))->toBe(1)
        ->and($again->fresh()->stage)->toBe('expired')->and(UpgradeOfferBuyback::withoutGlobalScopes(Tenancy::SCOPES)->where('installed_machine_id', $m->id)->whereNotNull('live_flag')->count())->toBe(0)
        ->and(fn () => ($this->do)(fn () => ($this->svc)()->accept($again->fresh(), '', $this->bde)))->toThrow(FieldRuleException::class);
});

it('keeps offers to the branches people work in, and shows them on screen with the Today board and the reports', function () {
    $m = ($this->machine)();
    $offer = ($this->sent)([($this->back)($m)]);
    ($this->do)(fn () => ($this->svc)()->accept($offer, '', $this->bde));

    $seen = fn ($user) => ($this->do)(function () use ($user) {
        $this->actingAs($user);

        return [InstalledMachine::query()->count(), UpgradeOffer::query()->count()];
    });
    expect($seen($this->bde))->toBe([1, 1])->and($seen($this->mumbai))->toBe([0, 0]);

    Livewire::actingAs($this->mumbai)->test(OfferShow::class, ['offer' => $offer->fresh()])->assertForbidden();
    Livewire::actingAs($this->bde)->test(MachineList::class)->assertSeeHtml('wire:key="ib-'.$m->id.'"')->assertSee('Warranty / CMC ending within 60 days');
    Livewire::actingAs($this->bde)->withQueryParams(['show' => 'to_collect'])->test(OfferList::class)->assertSeeHtml('wire:key="uo-'.$offer->id.'"');
    Livewire::actingAs($this->bde)->test(OfferShow::class, ['offer' => $offer->fresh()])->assertSee('Collected…')->assertSee('2,11,200.00');

    $pdf = $this->actingAs($this->bde)->get(route('installed-base.offers.pdf', $offer));
    expect($pdf->status())->toBe(200)->and($pdf->headers->get('content-type'))->toBe('application/pdf');

    $tiles = ($this->do)(function () {
        $this->actingAs($this->bde);

        return collect(app(TodayBoard::class)->tiles($this->bde))->keyBy('key');
    });
    expect($tiles['cover_ending']['count'])->toBe(1)->and($tiles['buybacks_to_collect']['count'])->toBe(1);

    $rows = fn (string $key) => ($this->do)(function () use ($key) {
        $report = app(ReportCatalog::class)->find($key);
        $this->actingAs($this->manager);

        return collect(iterator_to_array($report->rows(ReportInput::resolve($report, [], $this->manager), $this->manager), false));
    });
    expect($rows('installed-base')->pluck('serial_no')->all())->toBe(['MON-001'])
        ->and($rows('buybacks')->first()['stage_label'])->toBe('Accepted')->and((string) $rows('buybacks')->first()['buyback_value'])->toBe('12800.00');
});

it('makes an offer on the form, with the buyback suggested as it is typed', function () {
    $m = ($this->machine)();

    Livewire::actingAs($this->bde)->withQueryParams(['customer' => (string) $this->hospital->id, 'machine' => (string) $m->id])->test(OfferForm::class)
        ->set('locationId', (string) $this->ahd->id)
        ->set('rows.0.item_id', (string) $this->monitor->id)->set('rows.0.unit_id', (string) $this->monitor->base_unit_id)->set('rows.0.quantity', '2')
        ->assertSee('Suggested ₹ 12,800')->assertSee('2,11,200.00')
        ->call('save')->assertHasNoErrors()->assertRedirect();

    expect((string) UpgradeOffer::withoutGlobalScopes(Tenancy::SCOPES)->sole()->net_payable)->toBe('211200.00');
});
