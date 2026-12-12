<?php

use App\Modules\Analytics\Services\TodayBoard;
use App\Modules\Calls\Http\Livewire\CallDashboard;
use App\Modules\Calls\Http\Livewire\CallList;
use App\Modules\Calls\Http\Livewire\CallShow;
use App\Modules\Calls\Http\Livewire\LeadCallsPanel;
use App\Modules\Calls\Http\Livewire\MyCalls;
use App\Modules\Calls\Models\CallCheck;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Notifications\MissedCallNotification;
use App\Modules\Calls\Services\CallAccess;
use App\Modules\Calls\Services\CallFigures;
use App\Modules\Calls\Services\CallService;
use App\Modules\Calls\Services\CallSweep;
use App\Modules\CRM\Enums\LeadStage;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Calls (CL1). Today is 25 Nov 2026, 11:00. Tanvi (tele-caller) and Bhavin (BDE) are on the manager's team; Omar (BDE) is on no team; the CAPA owner has no call rights.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-11-25 11:00:00');
    Notification::fake();
    Storage::fake('local');

    $this->acme = makeCompany('ACME', ['state_code' => '24']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);

    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->tanvi = makeUser(['Tele-caller'], [$this->acme], [$this->ahd]);
    $this->bhavin = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->omar = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->capa = makeUser(['CAPA Owner'], [$this->acme]);
    makeTeam($this->acme, $this->manager, [$this->tanvi, $this->bhavin]);

    $this->log = fn ($user, array $input = [], string $source = 'manual') => inCompany($this->acme, fn () => app(CallService::class)->log([
        'direction' => 'outgoing', 'outcome' => 'connected', 'phone' => '9825012345', 'started_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'), 'duration' => '120',
        ...$input,
    ], $user, $source)['call']);
    $this->at = fn (string $time) => '2026-11-25 '.$time;
    $this->wav = function (string $name = 'call.wav'): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'wav');
        $samples = str_repeat("\0\0", 8000);
        file_put_contents($path, 'RIFF'.pack('V', 36 + strlen($samples)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', strlen($samples)).$samples);

        return new UploadedFile($path, $name, 'audio/wav', null, true);
    };
});

it('keeps the number in one form, finds the person’s lead, and counts a connected call as contact', function () {
    $lead = makeLead($this->acme, $this->tanvi, $this->ahd, ['mobile' => '9825012345']);
    expect($lead->stage)->toBe(LeadStage::New);

    $call = ($this->log)($this->tanvi, ['phone' => '+91 98250-12345', 'duration' => '3:20', 'started_at' => ($this->at)('10:30:00')]);

    expect($call->phone)->toBe('9825012345')
        ->and($call->duration_seconds)->toBe(200)
        ->and($call->lead_id)->toBe($lead->id)
        ->and($call->user_id)->toBe($this->tanvi->id);

    $fresh = $lead->fresh();
    expect($fresh->stage)->toBe(LeadStage::Contacted)
        ->and($fresh->last_contacted_at->format('Y-m-d H:i:s'))->toBe('2026-11-25 10:30:00');

    // an older call never moves the contact back
    ($this->log)($this->tanvi, ['started_at' => ($this->at)('09:00:00')]);
    expect($lead->fresh()->last_contacted_at->format('H:i'))->toBe('10:30');
});

it('refuses an outcome that does not fit, a time in the future or too far back, and a number that is not one; talk time only on a connected call', function () {
    $fails = function (array $input, string $key) {
        try {
            ($this->log)($this->tanvi, $input);
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey($key);

            return;
        }

        $this->fail("No refusal for {$key}");
    };

    $fails(['outcome' => 'missed'], 'call.outcome');                      // a call you made cannot be "missed"
    $fails(['direction' => 'incoming', 'outcome' => 'busy'], 'call.outcome');
    $fails(['started_at' => ($this->at)('12:00:00')], 'call.started_at');  // an hour ahead
    $fails(['started_at' => '2026-08-01 10:00:00'], 'call.started_at');    // more than 90 days back
    $fails(['phone' => 'abc'], 'call.phone');
    $fails(['duration' => '3:75'], 'call.duration');

    $missed = ($this->log)($this->tanvi, ['direction' => 'incoming', 'outcome' => 'missed', 'duration' => '90']);
    expect($missed->duration_seconds)->toBe(0);
});

it('never names or matches a lead the person may not see', function () {
    $theirs = makeLead($this->acme, $this->omar, $this->ahd, ['mobile' => '9825099999']);

    $call = ($this->log)($this->tanvi, ['phone' => '9825099999']);
    expect($call->lead_id)->toBeNull()
        ->and($theirs->fresh()->last_contacted_at)->toBeNull();

    expect(fn () => ($this->log)($this->tanvi, ['lead_id' => (string) $theirs->id]))->toThrow(ValidationException::class);
});

it('keeps a call a phone sends twice once', function () {
    $first = inCompany($this->acme, fn () => app(CallService::class)->log(['direction' => 'incoming', 'outcome' => 'missed', 'phone' => '9876500091',
        'started_at' => ($this->at)('10:00:00'), 'device_call_id' => 'android-1'], $this->tanvi, 'device'));
    $again = inCompany($this->acme, fn () => app(CallService::class)->log(['direction' => 'incoming', 'outcome' => 'missed', 'phone' => '9876500091',
        'started_at' => ($this->at)('10:00:00'), 'device_call_id' => 'android-1'], $this->tanvi, 'device'));

    expect($first['created'])->toBeTrue()
        ->and($again['created'])->toBeFalse()
        ->and($again['call']->id)->toBe($first['call']->id)
        ->and($first['call']->source)->toBe('device')
        ->and(inCompany($this->acme, fn () => PhoneCall::query()->count()))->toBe(1);
});

it('never changes or deletes what happened on a call', function () {
    $call = ($this->log)($this->tanvi);

    expect(fn () => inCompany($this->acme, fn () => $call->forceFill(['outcome' => 'busy'])->save()))->toThrow(LogicException::class)
        ->and(fn () => inCompany($this->acme, fn () => $call->fresh()->delete()))->toThrow(LogicException::class);
});

it('shows a manager the team’s calls and a salesperson only their own; someone without the right sees none', function () {
    ($this->log)($this->tanvi);
    ($this->log)($this->bhavin);
    ($this->log)($this->omar);
    ($this->log)($this->manager);

    $sees = fn ($user) => inCompany($this->acme, fn () => app(CallAccess::class)->restrict(PhoneCall::query(), $user)->count());

    expect($sees($this->manager))->toBe(3)   // own, Tanvi's and Bhavin's — not Omar's
        ->and($sees($this->bhavin))->toBe(1)
        ->and($sees($this->omar))->toBe(1)
        ->and($sees($this->capa))->toBe(0)
        ->and($this->capa->can('viewAny', PhoneCall::class))->toBeFalse();
});

it('keeps a missed call on the call-back list until a later call with the number gets through, by anyone', function () {
    $toReturn = fn () => inCompany($this->acme, fn () => PhoneCall::query()->toReturn(now(), 3)->count());

    ($this->log)($this->tanvi, ['direction' => 'incoming', 'outcome' => 'missed', 'phone' => '9876500091', 'started_at' => ($this->at)('10:00:00')]);
    ($this->log)($this->tanvi, ['direction' => 'incoming', 'outcome' => 'rejected', 'phone' => '9876500092', 'started_at' => '2026-11-21 10:00:00']);   // 4 days ago: out of the window
    expect($toReturn())->toBe(1);

    ($this->log)($this->tanvi, ['outcome' => 'not_answered', 'phone' => '9876500091', 'started_at' => ($this->at)('10:30:00')]);
    expect($toReturn())->toBe(1);   // tried, but nobody got through

    ($this->log)($this->bhavin, ['phone' => '9876500091', 'started_at' => ($this->at)('10:45:00')]);
    expect($toReturn())->toBe(0);   // Bhavin got through: it is no longer anybody's to call back
});

it('tells the person once, the manager once after the escalation time, and stamps a missed call that was got through to', function () {
    $missed = ($this->log)($this->tanvi, ['direction' => 'incoming', 'outcome' => 'missed', 'phone' => '9876500091', 'started_at' => ($this->at)('10:50:00')]);
    $sweep = fn () => app(CallSweep::class)->run(now());

    expect($sweep())->toBe(['returned' => 0, 'alerted' => 1, 'escalated' => 0])
        ->and($sweep())->toBe(['returned' => 0, 'alerted' => 0, 'escalated' => 0]);

    Carbon::setTestNow('2026-11-25 11:51:00');   // an hour after the call
    expect($sweep())->toBe(['returned' => 0, 'alerted' => 0, 'escalated' => 1])
        ->and($sweep()['escalated'])->toBe(0);

    Notification::assertSentToTimes($this->tanvi, MissedCallNotification::class, 1);
    Notification::assertSentToTimes($this->manager, MissedCallNotification::class, 1);

    $back = ($this->log)($this->tanvi, ['phone' => '9876500091', 'started_at' => '2026-11-25 11:55:00']);
    expect($sweep()['returned'])->toBe(1);
    $stamped = inCompany($this->acme, fn () => $missed->fresh());
    expect($stamped->returned_by_call_id)->toBe($back->id)
        ->and($stamped->returned_at->format('H:i'))->toBe('11:55');
});

it('keeps a recording of a connected call for its caller, and lets them and a manager who may listen hear it — nobody else', function () {
    $call = ($this->log)($this->tanvi);
    $missed = ($this->log)($this->tanvi, ['direction' => 'incoming', 'outcome' => 'missed', 'phone' => '9876500091']);
    $service = app(CallService::class);

    expect(fn () => inCompany($this->acme, fn () => $service->addRecording($missed, ($this->wav)(), $this->tanvi)))->toThrow(FieldRuleException::class)
        ->and(fn () => inCompany($this->acme, fn () => $service->addRecording($call, ($this->wav)(), $this->bhavin)))->toThrow(FieldRuleException::class);   // not his call

    $kept = inCompany($this->acme, fn () => $service->addRecording($call, ($this->wav)('Krishna Tools.wav'), $this->tanvi));
    expect($kept->recording_name)->toBe('Krishna Tools.wav')
        ->and($kept->recording_mime)->toBeIn(['audio/x-wav', 'audio/wav'])
        ->and(Storage::disk('local')->exists($kept->recording_path))->toBeTrue()
        ->and(fn () => inCompany($this->acme, fn () => $service->addRecording($kept, ($this->wav)(), $this->tanvi)))->toThrow(FieldRuleException::class);

    $this->actingAs($this->tanvi)->get(route('calls.recording', $call))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $this->actingAs($this->manager)->get(route('calls.recording', ['call' => $call, 'download' => 1]))->assertOk();
    $this->actingAs($this->bhavin)->get(route('calls.recording', $call))->assertNotFound();   // not a call he may see
    $this->actingAs($this->capa)->get(route('calls.recording', $call))->assertNotFound();
});

it('reviews a connected call once, by the caller’s manager and never by the caller, and works the score out', function () {
    $checks = inCompany($this->acme, fn () => collect([['GREET', 1], ['NEED', 3], ['NEXT', 2]])->map(fn ($c, $i) => CallCheck::query()->create(['code' => $c[0], 'name' => $c[0], 'weight' => $c[1], 'sort_order' => $i, 'status' => 'active'])));
    [$greet, $need, $next] = $checks->all();
    $call = ($this->log)($this->tanvi);
    $own = ($this->log)($this->manager);
    $short = ($this->log)($this->tanvi, ['outcome' => 'not_answered']);
    $review = fn ($call, $by, array $ratings) => inCompany($this->acme, fn () => app(CallService::class)->review($call, $ratings, 'Ask for quantities', $by));
    $all = [$greet->id => 'yes', $need->id => 'partly', $next->id => 'na'];

    expect(fn () => $review($call, $this->manager, [$greet->id => 'yes']))->toThrow(ValidationException::class);   // every check must be rated
    expect(fn () => $review($own, $this->manager, $all))->toThrow(FieldRuleException::class, 'Nobody reviews their own calls.');
    expect(fn () => $review($short, $this->manager, $all))->toThrow(FieldRuleException::class, 'Only a call where somebody talked can be reviewed.');
    expect(fn () => $review($call, $this->bhavin, $all))->toThrow(FieldRuleException::class, 'You do not review calls.');

    // done 1 × 1 + partly 3 × ½ = 2.5 of the 4 that applied (the next step did not apply) = 62.50
    $made = $review($call, $this->manager, $all);
    expect((string) $made->score)->toBe('62.50')
        ->and(inCompany($this->acme, fn () => $made->lines()->count()))->toBe(3)
        ->and(fn () => $review($call, $this->manager, $all))->toThrow(FieldRuleException::class, 'This call has already been reviewed.');

    // changing the checklist later never changes the review
    inCompany($this->acme, fn () => $need->update(['weight' => 10, 'name' => 'Renamed']));
    expect(inCompany($this->acme, fn () => $made->fresh()->lines()->where('check_name', 'NEED')->value('weight')))->toBe(3);
});

it('scores a review out of 100 from weights and ratings, half up, and leaves out what did not apply', function () {
    expect(CallFigures::score([['weight' => 3, 'rating' => 'yes'], ['weight' => 1, 'rating' => 'no']]))->toBe('75.00')
        ->and(CallFigures::score([['weight' => 1, 'rating' => 'partly'], ['weight' => 2, 'rating' => 'partly']]))->toBe('50.00')
        ->and(CallFigures::score([['weight' => 3, 'rating' => 'yes'], ['weight' => 3, 'rating' => 'partly'], ['weight' => 1, 'rating' => 'no']]))->toBe('64.29')   // 4.5 ÷ 7
        ->and(CallFigures::score([['weight' => 2, 'rating' => 'na']]))->toBeNull();
});

it('works the dashboard out by hand: totals, each person’s day, the time between calls and the busy hours', function () {
    // Tanvi: 10:00 made, 120 s; 10:05 not answered; 10:20 missed from an unknown number; 10:40 made, 60 s
    ($this->log)($this->tanvi, ['phone' => '9876500001', 'started_at' => ($this->at)('10:00:00'), 'duration' => '120']);
    ($this->log)($this->tanvi, ['phone' => '9876500002', 'started_at' => ($this->at)('10:05:00'), 'outcome' => 'not_answered']);
    ($this->log)($this->tanvi, ['phone' => '9876500003', 'started_at' => ($this->at)('10:20:00'), 'direction' => 'incoming', 'outcome' => 'missed']);
    ($this->log)($this->tanvi, ['phone' => '9876500004', 'started_at' => ($this->at)('10:40:00'), 'duration' => '60']);
    // Bhavin: 09:00 made, 300 s; 09:30 received, 30 s
    ($this->log)($this->bhavin, ['phone' => '9876500005', 'started_at' => ($this->at)('09:00:00'), 'duration' => '300']);
    ($this->log)($this->bhavin, ['phone' => '9876500001', 'started_at' => ($this->at)('09:30:00'), 'direction' => 'incoming', 'duration' => '30']);

    $figures = app(CallFigures::class);
    [$totals, $people, $hours] = inCompany($this->acme, function () use ($figures) {
        $calls = $figures->calls($this->manager, CarbonImmutable::parse('2026-11-25 00:00:00'), CarbonImmutable::parse('2026-11-25 23:59:59'));

        return [$figures->totals($calls), $figures->byPerson($calls, $this->manager, 3), $figures->byHour($calls)];
    });

    expect($totals)->toBe(['calls' => 6, 'outgoing' => 4, 'incoming' => 2, 'connected' => 4, 'missed' => 1, 'not_answered' => 1,
        'talk_seconds' => 510, 'average_seconds' => 127, 'numbers' => 5, 'leads' => 0]);   // 510 ÷ 4 connected = 127.5 → 127

    // Bhavin first (330 s talk): 09:00 → 09:30:30 is 1,830 s less 330 talk = 1,500 between. Tanvi: 10:00 → 10:41 is 2,460 s less 180 = 2,280.
    expect(array_column($people, 'name'))->toBe([$this->bhavin->name, $this->tanvi->name])
        ->and($people[0]['between_seconds'])->toBe(1500)
        ->and($people[1]['between_seconds'])->toBe(2280)
        ->and($people[1]['talk_seconds'])->toBe(180)
        ->and($people[1]['average_seconds'])->toBe(90)
        ->and($people[1]['to_call_back'])->toBe(1)
        ->and($people[0]['to_call_back'])->toBe(0);

    expect($hours['outgoing'][9])->toBe(1)->and($hours['incoming'][9])->toBe(1)
        ->and($hours['outgoing'][10])->toBe(3)->and($hours['incoming'][10])->toBe(1);
});

it('puts a tile for missed calls on the Today board of who may see calls, counting the call-back list', function () {
    ($this->log)($this->tanvi, ['direction' => 'incoming', 'outcome' => 'missed', 'phone' => '9876500091', 'started_at' => ($this->at)('10:00:00')]);

    $tiles = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return inCompany($this->acme, fn () => collect(app(TodayBoard::class)->tiles($user))->keyBy('key'));
    };

    expect($tiles($this->tanvi)['calls_to_return']['count'])->toBe(1)
        ->and($tiles($this->manager)['calls_to_return']['count'])->toBe(1)
        ->and($tiles($this->bhavin)['calls_to_return']['count'])->toBe(0)
        ->and($tiles($this->capa)->has('calls_to_return'))->toBeFalse();
});

it('gives a tele-caller a desk with the call-back list and a log form, and the lead page a calls panel', function () {
    $lead = makeLead($this->acme, $this->tanvi, $this->ahd, ['mobile' => '9825012345', 'name' => 'Krishna Tools']);
    $missed = ($this->log)($this->tanvi, ['direction' => 'incoming', 'outcome' => 'missed', 'phone' => '9876500091', 'started_at' => ($this->at)('10:00:00')]);

    Livewire::actingAs($this->tanvi)->test(MyCalls::class)
        ->assertSeeHtml('wire:key="tr-'.$missed->id.'"')
        ->assertSee('Make a lead')
        ->assertSee('Krishna Tools')   // a new lead not contacted yet
        ->call('openLog', '9825012345', $lead->id)
        ->set('entry.duration', '2:05')
        ->call('saveCall')
        ->assertHasNoErrors()
        ->assertSee('Call with 98250 12345 recorded');

    expect(inCompany($this->acme, fn () => PhoneCall::query()->where('lead_id', $lead->id)->value('duration_seconds')))->toBe(125);

    Livewire::actingAs($this->tanvi)->test(LeadCallsPanel::class, ['leadId' => $lead->id])->assertSee('Log a call')->assertSee('Calls');
    Livewire::actingAs($this->capa)->test(MyCalls::class)->assertForbidden();
});

it('opens the calls list, the dashboard and a call’s page for the manager, and refuses who may not', function () {
    $call = ($this->log)($this->tanvi, ['phone' => '9876500001']);

    Livewire::actingAs($this->manager)->test(CallList::class)->assertSeeHtml('wire:key="call-'.$call->id.'"');
    Livewire::actingAs($this->manager)->test(CallList::class)->set('show', 'to_return')->assertDontSeeHtml('wire:key="call-'.$call->id.'"');
    Livewire::actingAs($this->manager)->test(CallDashboard::class)->assertSee($this->tanvi->name)->assertSee('2m 00s');
    Livewire::actingAs($this->manager)->test(CallShow::class, ['call' => $call])->assertSee('Quality review');

    Livewire::actingAs($this->omar)->test(CallShow::class, ['call' => $call])->assertForbidden();
    Livewire::actingAs($this->capa)->test(CallDashboard::class)->assertForbidden();
    $this->actingAs($this->manager)->get(route('calls.checklist'))->assertOk();
    $this->actingAs($this->tanvi)->get(route('calls.checklist'))->assertForbidden();
});

it('reports the calls and each person’s performance from the same figures as the dashboard', function () {
    ($this->log)($this->tanvi, ['phone' => '9876500001', 'started_at' => ($this->at)('10:00:00'), 'duration' => '120']);
    ($this->log)($this->bhavin, ['phone' => '9876500002', 'started_at' => ($this->at)('09:00:00'), 'duration' => '300']);
    ($this->log)($this->omar, ['phone' => '9876500003', 'started_at' => ($this->at)('09:00:00')]);   // not the manager's

    $catalog = app(ReportCatalog::class);
    $this->actingAs($this->manager);
    app(TenantContext::class)->flush();

    [$register, $performance] = inCompany($this->acme, function () use ($catalog) {
        $input = fn ($report) => ReportInput::resolve($report, ['from' => '2026-11-25', 'to' => '2026-11-25'], $this->manager);
        $register = $catalog->find('call-register');
        $performance = $catalog->find('call-performance');

        return [iterator_to_array($register->rows($input($register), $this->manager)), iterator_to_array($performance->rows($input($performance), $this->manager))];
    });

    expect($register)->toHaveCount(2)
        ->and(array_column($register, 'talk_seconds'))->toBe([120, 300])
        ->and(array_column($performance, 'name'))->toBe([$this->bhavin->name, $this->tanvi->name])
        ->and(array_column($performance, 'talk'))->toBe(['5m 00s', '2m 00s']);
});
