<?php

use App\Modules\Shared\Http\Livewire\Audit\UserActivityDashboard;
use App\Modules\Shared\Services\NavigationMenu;
use App\Modules\Shared\Services\UserActivity;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * The user activity dashboard. Today is 12 Oct 2026. Hand-counted:
 *  Asha made 5 changes (3 created, 1 updated, 1 approved) in the last week, mostly on "leads" (4 of 5); Bala signed in yesterday and changed nothing; Chitra has never signed in;
 *  Dev last signed in 60 days ago; Esha's account is switched off; Farid belongs to another company. Asha also made 2 changes 20 days ago (inside 30 days, outside 7).
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');

    $this->acme = makeCompany('ACME');
    $this->globex = makeCompany('GLOBEX');
    seedDefaults($this->acme);
    makeLocation($this->acme, 'AHD');

    $this->admin = makeUser(['Company Admin'], [$this->acme], null, ['name' => 'Admin', 'last_login_at' => '2026-10-12 08:00:00']);
    $this->asha = makeUser(['Sales Manager'], [$this->acme], null, ['name' => 'Asha', 'last_login_at' => '2026-10-11 10:00:00']);
    $this->bala = makeUser(['Sales Manager'], [$this->acme], null, ['name' => 'Bala', 'last_login_at' => '2026-10-11 18:00:00']);
    $this->chitra = makeUser(['Sales Manager'], [$this->acme], null, ['name' => 'Chitra', 'last_login_at' => null]);
    $this->dev = makeUser(['Sales Manager'], [$this->acme], null, ['name' => 'Dev', 'last_login_at' => '2026-08-13 10:00:00']);
    $this->esha = makeUser(['Sales Manager'], [$this->acme], null, ['name' => 'Esha', 'last_login_at' => '2026-10-01 10:00:00', 'is_active' => false]);
    $this->farid = makeUser(['Company Admin'], [$this->globex], null, ['name' => 'Farid', 'last_login_at' => '2026-10-12 07:00:00']);

    $this->log = fn ($company, $user, string $area, string $event, string $moment) => Carbon::withTestNow($moment, fn () => inCompany($company, fn () => activity($area)->causedBy($user)->event($event)->log($event)));
    $this->report = fn (int $days = 30) => inCompany($this->acme, function () use ($days) {
        $this->actingAs($this->admin);
        app(TenantContext::class)->flush();

        return app(UserActivity::class)->forPeriod($days);
    });
    $this->scenario = function () {
        foreach ([['leads', 'created'], ['leads', 'created'], ['leads', 'updated'], ['leads', 'created'], ['approvals', 'approved']] as $n => [$area, $event]) {
            ($this->log)($this->acme, $this->asha, $area, $event, sprintf('2026-10-%02d 11:00:00', 7 + $n));
        }

        ($this->log)($this->acme, $this->asha, 'items', 'created', '2026-09-22 11:00:00');
        ($this->log)($this->acme, $this->asha, 'items', 'updated', '2026-09-22 12:00:00');
        ($this->log)($this->globex, $this->farid, 'leads', 'created', '2026-10-10 11:00:00');   // another company: never counted here
    };
});

afterEach(fn () => Carbon::setTestNow());

it('counts each person’s changes, what they mostly work on, and when they last signed in', function () {
    ($this->scenario)();
    $report = ($this->report)(30);
    $people = collect($report['people'])->keyBy('name');

    expect($report['days'])->toBe(30)
        ->and($people['Asha'])->toMatchArray(['actions' => 7, 'created' => 4, 'updated' => 2, 'other' => 1, 'busiest' => 'leads', 'status' => 'active', 'days_since_login' => 1])
        ->and($people['Asha']['last_action_at'])->toStartWith('2026-10-11')
        ->and($people['Bala'])->toMatchArray(['actions' => 0, 'status' => 'viewing', 'busiest' => null, 'last_action_at' => null])
        ->and($people['Chitra'])->toMatchArray(['status' => 'never', 'last_login_at' => null, 'days_since_login' => null])
        ->and($people['Dev'])->toMatchArray(['status' => 'dormant', 'days_since_login' => 60])
        ->and($people['Esha'])->toMatchArray(['status' => 'switched_off', 'switched_off' => true])
        ->and($people->has('Farid'))->toBeFalse()                                  // another company's member
        ->and(array_column($report['people'], 'name')[0])->toBe('Asha');          // most active first
});

it('summarises the period without counting switched-off accounts', function () {
    ($this->scenario)();

    // 6 members of ACME, one switched off → 5 people: Admin, Asha, Bala, Chitra, Dev
    expect(($this->report)(30)['summary'])->toBe(['members' => 5, 'active' => 1, 'signed_in' => 3, 'never' => 1, 'dormant' => 1, 'actions' => 7]);
});

it('narrows to the period asked for, and falls back to 30 days for anything else', function () {
    ($this->scenario)();

    $week = ($this->report)(7);
    $asha = collect($week['people'])->firstWhere('name', 'Asha');

    expect($week['days'])->toBe(7)->and($asha['actions'])->toBe(5)->and($week['since'])->toBe('2026-10-06')
        ->and(($this->report)(999)['days'])->toBe(30)
        // Dev last signed in 60 days ago: dormant over 30 days, but inside a 90-day window that sign-in counts, so he is only "signed in, no changes"
        ->and(collect(($this->report)(90)['people'])->firstWhere('name', 'Dev')['status'])->toBe('viewing');
});

it('lists where the changes were and fills every day of the period', function () {
    ($this->scenario)();
    $report = ($this->report)(30);

    expect($report['areas'])->toBe([['area' => 'leads', 'actions' => 4], ['area' => 'items', 'actions' => 2], ['area' => 'approvals', 'actions' => 1]])
        ->and($report['daily'])->toHaveCount(30)->and($report['daily'][29]['date'])->toBe('2026-10-12')->and($report['daily'][0]['date'])->toBe('2026-09-13')
        ->and(array_sum(array_column($report['daily'], 'actions')))->toBe(7)
        ->and(collect($report['daily'])->firstWhere('date', '2026-10-09')['actions'])->toBe(1)
        ->and(collect($report['daily'])->firstWhere('date', '2026-10-12')['actions'])->toBe(0);
});

it('shows the page to someone who may read the audit log, and to nobody else', function () {
    ($this->scenario)();

    Livewire::actingAs($this->admin)->test(UserActivityDashboard::class)->assertOk()->assertSee('Asha')->assertSee('Never signed in')->assertSee('Dormant')->assertDontSee('Farid');
    Livewire::actingAs($this->admin)->test(UserActivityDashboard::class)->set('days', '7')->assertOk()->assertSee('Last 7 days');
    Livewire::actingAs($this->admin)->test(UserActivityDashboard::class)->set('days', 'abc')->assertOk();   // never an error page
    Livewire::actingAs($this->asha)->test(UserActivityDashboard::class)->assertForbidden();
});

it('is on the administration menu for people who may read the audit log', function () {
    $menu = fn ($user) => collect(app(NavigationMenu::class)->for($user))->flatMap(fn ($s) => collect($s['items'])->pluck('label'))->all();

    expect($menu($this->admin))->toContain('User activity')->and($menu($this->asha))->not->toContain('User activity');
});
