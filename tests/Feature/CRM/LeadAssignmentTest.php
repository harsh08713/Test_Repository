<?php

use App\Modules\CRM\Http\Livewire\Leads\LeadAssignmentRules;
use App\Modules\CRM\Models\Lead;
use App\Modules\CRM\Models\LeadAssignmentRule;
use App\Modules\CRM\Models\LeadTransfer;
use App\Modules\CRM\Notifications\LeadsAssignedNotification;
use App\Modules\CRM\Services\LeadAssigner;
use App\Modules\CRM\Services\LeadTransferService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/* Lead assignment rules (CL1). Today is 25 Nov 2026, 11:00. Bhavin and Tanvi work at Ahmedabad, Chirag at Surat; all three are on the manager's team; Omar is on no team. */

beforeEach(function () {
    Carbon::setTestNow('2026-11-25 11:00:00');
    Notification::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD');
    $this->srt = makeLocation($this->acme, 'SRT');

    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->bhavin = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->tanvi = makeUser(['Tele-caller'], [$this->acme], [$this->ahd]);
    $this->chirag = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->srt]);
    $this->omar = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    makeTeam($this->acme, $this->manager, [$this->bhavin, $this->tanvi, $this->chirag]);

    $this->rule = fn (array $members, array $over = []) => inCompany($this->acme, fn () => app(LeadAssigner::class)->save(null, [
        'name' => 'Ahmedabad pool', 'location_id' => (string) $this->ahd->id, 'method' => 'round_robin', 'member_ids' => array_map(fn ($u) => (string) $u->id, $members),
        'source_ids' => [], 'priority' => '10', 'skip_on_leave' => true, 'status' => 'active', ...$over,
    ], $this->manager));
    // a lead that arrives in the pool a minute later
    $this->arrives = function (array $lead = [], $location = null) {
        Carbon::setTestNow(now()->addMinute());

        return makeLead($this->acme, $this->manager, $location ?? $this->ahd, ['assigned_to' => '', 'lead_source_id' => (string) leadSourceId($this->acme, 'INDIAMART'), ...$lead]);
    };
    $this->run = fn () => inCompany($this->acme, fn () => app(LeadAssigner::class)->run(now()));
    $this->owner = fn (Lead $lead) => Lead::withoutGlobalScopes()->whereKey($lead->id)->value('assigned_to');
});

it('gives each new lead in the pool to the next person in turn, as a recorded hand-over the person is told about', function () {
    $rule = ($this->rule)([$this->bhavin, $this->tanvi]);
    $leads = [($this->arrives)(), ($this->arrives)(), ($this->arrives)()];

    expect(($this->run)())->toBe(3)
        ->and(array_map($this->owner, $leads))->toBe([$this->bhavin->id, $this->tanvi->id, $this->bhavin->id])
        ->and(($this->run)())->toBe(0);   // nothing left in the pool

    $transfer = inCompany($this->acme, fn () => LeadTransfer::query()->where('lead_id', $leads[0]->id)->first());
    expect($transfer->reason)->toContain('Ahmedabad pool')
        ->and($transfer->transferred_by)->toBe($this->manager->id)
        ->and($transfer->from_user_id)->toBeNull();

    Notification::assertSentToTimes($this->bhavin, LeadsAssignedNotification::class, 2);
    Notification::assertSentToTimes($this->tanvi, LeadsAssignedNotification::class, 1);

    $fresh = inCompany($this->acme, fn () => $rule->fresh());
    expect($fresh->assigned_count)->toBe(3)->and($fresh->last_user_id)->toBe($this->bhavin->id);

    // the turn carries on from where it stopped
    $next = ($this->arrives)();
    ($this->run)();
    expect(($this->owner)($next))->toBe($this->tanvi->id);
});

it('takes only leads that arrive after it is switched on, in its branch, from its sources, and still in the pool', function () {
    $before = makeLead($this->acme, $this->manager, $this->ahd, ['assigned_to' => '']);
    Carbon::setTestNow(now()->addMinute());
    ($this->rule)([$this->bhavin], ['source_ids' => [(string) leadSourceId($this->acme, 'INDIAMART')]]);

    $surat = ($this->arrives)([], $this->srt);
    $reference = ($this->arrives)(['lead_source_id' => (string) leadSourceId($this->acme, 'REFERENCE')]);
    $taken = ($this->arrives)(['assigned_to' => (string) $this->tanvi->id]);
    $fits = ($this->arrives)();

    expect(($this->run)())->toBe(1)
        ->and(($this->owner)($fits))->toBe($this->bhavin->id)
        ->and(($this->owner)($before))->toBeNull()
        ->and(($this->owner)($surat))->toBeNull()
        ->and(($this->owner)($reference))->toBeNull()
        ->and(($this->owner)($taken))->toBe($this->tanvi->id);
});

it('gives a lead to whoever has the fewest open leads, the list order breaking a tie', function () {
    makeLead($this->acme, $this->manager, $this->ahd, ['assigned_to' => (string) $this->bhavin->id]);
    makeLead($this->acme, $this->manager, $this->ahd, ['assigned_to' => (string) $this->bhavin->id]);
    ($this->rule)([$this->bhavin, $this->tanvi], ['method' => 'fewest_open']);

    $a = ($this->arrives)();
    $b = ($this->arrives)();
    $c = ($this->arrives)();
    ($this->run)();

    // Tanvi 0 → 1 → 2 against Bhavin's 2; at 2 each the list's first, Bhavin
    expect(array_map($this->owner, [$a, $b, $c]))->toBe([$this->tanvi->id, $this->tanvi->id, $this->bhavin->id]);
});

it('skips people who are switched off or on approved leave today, and says so when nobody can take a lead', function () {
    $rule = ($this->rule)([$this->bhavin, $this->tanvi]);
    $this->tanvi->forceFill(['is_active' => false])->save();
    $first = ($this->arrives)();
    ($this->run)();
    expect(($this->owner)($first))->toBe($this->bhavin->id);

    // Bhavin on approved leave today (through his employee file)
    $type = DB::table('leave_types')->insertGetId(['company_id' => $this->acme->id, 'code' => 'CL', 'name' => 'Casual leave', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $employee = DB::table('employees')->insertGetId(['company_id' => $this->acme->id, 'code' => 'E1', 'location_id' => $this->ahd->id, 'user_id' => $this->bhavin->id,
        'name' => $this->bhavin->name, 'joining_date' => '2025-01-01', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('leave_requests')->insert(['company_id' => $this->acme->id, 'location_id' => $this->ahd->id, 'employee_id' => $employee, 'leave_type_id' => $type,
        'from_date' => '2026-11-25', 'to_date' => '2026-11-26', 'days' => 2, 'reason' => 'Family function', 'state' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

    $second = ($this->arrives)();
    expect(($this->run)())->toBe(0)
        ->and(($this->owner)($second))->toBeNull()
        ->and(inCompany($this->acme, fn () => $rule->fresh()->last_problem))->toContain('Nobody on the list could take a lead');
});

it('lets only someone who hands out leads save a rule, and only for people they manage who work leads in its branch', function () {
    $fails = function (array $members, string $message) {
        try {
            ($this->rule)($members);
        } catch (ValidationException $e) {
            expect(implode(' ', $e->errors()['rule.member_ids'] ?? []))->toContain($message);

            return;
        }

        $this->fail('No refusal');
    };

    $fails([$this->chirag], 'does not work in that branch');
    $fails([$this->omar], 'is not on a team you manage');
    $fails([], 'Put between 1 and');

    expect(fn () => inCompany($this->acme, fn () => app(LeadAssigner::class)->save(null, ['name' => 'Mine', 'location_id' => (string) $this->ahd->id, 'method' => 'round_robin',
        'member_ids' => [(string) $this->bhavin->id]], $this->bhavin)))->toThrow(AuthorizationException::class);
});

it('never hands over a lead somebody has already been given when only the pool is asked for', function () {
    $lead = makeLead($this->acme, $this->manager, $this->ahd, ['assigned_to' => (string) $this->tanvi->id]);

    expect(fn () => inCompany($this->acme, fn () => app(LeadTransferService::class)->transfer([$lead->id], $this->bhavin->id, 'rule', $this->manager, false, onlyFromPool: true)))
        ->toThrow(ValidationException::class, LeadTransferService::ALREADY_TAKEN);
    expect(($this->owner)($lead))->toBe($this->tanvi->id);
});

it('lets a manager make a rule on the screen and give the waiting leads out at once; a salesperson may not open it', function () {
    Livewire::actingAs($this->manager)->test(LeadAssignmentRules::class)
        ->call('newRule')
        ->set('rule.name', 'Ahmedabad pool')
        ->set('rule.location_id', (string) $this->ahd->id)
        ->set('rule.member_ids', [(string) $this->bhavin->id, (string) $this->tanvi->id])
        ->call('saveRule')
        ->assertHasNoErrors()
        ->assertSee('Saved “Ahmedabad pool”');

    $lead = ($this->arrives)();

    Livewire::actingAs($this->manager)->test(LeadAssignmentRules::class)->call('runNow')->assertSee('1 lead was given out.');
    expect(($this->owner)($lead))->toBe($this->bhavin->id)
        ->and(inCompany($this->acme, fn () => LeadAssignmentRule::query()->count()))->toBe(1);

    Livewire::actingAs($this->bhavin)->test(LeadAssignmentRules::class)->assertForbidden();
});
