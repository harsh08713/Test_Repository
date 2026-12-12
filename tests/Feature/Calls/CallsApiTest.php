<?php

use App\Modules\Calls\Models\PhoneCall;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/* POST /api/v1/calls: a phone's call log, each call answered on its own. Today is 25 Nov 2026, 11:00 (company time). */

beforeEach(function () {
    Carbon::setTestNow('2026-11-25 11:00:00');
    Notification::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD');
    $this->tanvi = makeUser(['Tele-caller'], [$this->acme], [$this->ahd]);
    $this->lead = makeLead($this->acme, $this->tanvi, $this->ahd, ['mobile' => '9825012345']);
});

it('records each call of a call log on its own: created, a call sent before kept once, and a bad one refused without stopping the rest', function () {
    $calls = [
        ['direction' => 'outgoing', 'outcome' => 'connected', 'phone' => '+91 98250 12345', 'started_at' => '2026-11-25T10:00:00+05:30', 'duration_seconds' => 95, 'device_call_id' => 'cl-1'],
        ['direction' => 'outgoing', 'outcome' => 'missed', 'phone' => '9876500091', 'started_at' => '2026-11-25T10:10:00+05:30', 'device_call_id' => 'cl-2'],
        ['direction' => 'incoming', 'outcome' => 'missed', 'phone' => '9876500092', 'started_at' => '2026-11-25T04:50:00Z', 'device_call_id' => 'cl-3', 'channel' => 'whatsapp'],
        ['direction' => 'outgoing', 'outcome' => 'connected', 'phone' => '9825012345', 'started_at' => '2026-11-25T10:00:00+05:30', 'duration_seconds' => 95, 'device_call_id' => 'cl-1'],
    ];

    $response = apiCall('POST', '/api/v1/calls', ['calls' => $calls], $this->tanvi, idem())->assertOk();

    expect(array_column($response->json('data'), 'status'))->toBe(['created', 'rejected', 'created', 'duplicate'])
        ->and($response->json('meta.created'))->toBe(2)
        ->and($response->json('meta.duplicate'))->toBe(1)
        ->and($response->json('meta.rejected'))->toBe(1)
        ->and($response->json('data.0.lead_id'))->toBe($this->lead->id)
        ->and($response->json('data.0.phone'))->toBe('9825012345')
        ->and($response->json('data.1.errors'))->toHaveKey('outcome');

    $kept = inCompany($this->acme, fn () => PhoneCall::query()->orderBy('id')->get());
    expect($kept)->toHaveCount(2)
        ->and($kept[0]->source)->toBe('device')
        ->and($kept[0]->duration_seconds)->toBe(95)
        ->and($kept[1]->started_at->format('H:i'))->toBe('10:20')   // 04:50 UTC is 10:20 in India
        ->and($kept[1]->channel)->toBe('whatsapp')
        ->and($this->lead->fresh()->last_contacted_at->format('H:i'))->toBe('10:00');
});

it('needs an Idempotency-Key, a call log of the right shape, and the right to log calls', function () {
    $one = ['calls' => [['direction' => 'outgoing', 'outcome' => 'connected', 'phone' => '9876500091', 'started_at' => '2026-11-25T10:00:00+05:30']]];

    apiCall('POST', '/api/v1/calls', $one, $this->tanvi)->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');
    apiCall('POST', '/api/v1/calls', ['calls' => []], $this->tanvi, idem())->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    apiCall('POST', '/api/v1/calls', ['calls' => array_fill(0, 101, $one['calls'][0])], $this->tanvi, idem())->assertStatus(422);

    Role::findByName('Tele-caller')->revokePermissionTo('phone_call.create');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    apiCall('POST', '/api/v1/calls', $one, $this->tanvi->fresh(), idem())->assertForbidden();
    expect(inCompany($this->acme, fn () => PhoneCall::query()->count()))->toBe(0);
});
