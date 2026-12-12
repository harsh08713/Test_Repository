<?php

use App\Modules\Masters\Http\Livewire\Locations\LocationForm;
use App\Modules\Shared\Services\GstRegistrations;
use Livewire\Livewire;

/*
 * A0 — a GST registration per branch. GST is registered per state: a branch supplies under its own GSTIN, or under the company's when it is in that GSTIN's
 * state; a branch in another state with no GSTIN of its own has no registration, and nothing is priced there until it has one (never a guess).
 */

beforeEach(function () {
    $this->acme = makeCompany('ACME', ['state_code' => '24', 'gstin' => gstinFor('24', 'ABCDE1234F'), 'pan' => 'ABCDE1234F']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);
    $this->mum = makeLocation($this->acme, 'MUM', ['state_code' => '27']);
    $this->admin = makeUser(['Company Admin'], [$this->acme]);
    $this->registrations = app(GstRegistrations::class);
});

it('supplies under the branch’s own GSTIN, else the company’s in its own state, and refuses a branch in another state with none', function () {
    $own = gstinFor('27', 'ABCDE1234F', '2');

    expect($this->registrations->forBranch($this->ahd))->toBe(['gstin' => gstinFor('24', 'ABCDE1234F'), 'state_code' => '24', 'problem' => null]);

    $refused = $this->registrations->forBranch($this->mum);
    expect($refused['gstin'])->toBeNull()->and($refused['problem'])->toContain('registered in state 24')->toContain('enter that GSTIN on the branch');

    $this->mum->forceFill(['gstin' => $own])->save();
    expect($this->registrations->forBranch($this->mum->fresh()))->toBe(['gstin' => $own, 'state_code' => '27', 'problem' => null]);

    // a company with no GSTIN keeps the old behaviour: the branch's state, no GSTIN
    $plain = makeCompany('PLAIN', ['state_code' => '24']);
    $pune = makeLocation($plain, 'PUN', ['state_code' => '27']);
    expect($this->registrations->forBranch($pune))->toBe(['gstin' => null, 'state_code' => '27', 'problem' => null]);
});

it('checks a branch’s GSTIN on the branch form: a real one, of the branch’s state, carrying the company’s PAN', function () {
    $form = fn (string $gstin) => Livewire::actingAs($this->admin)->test(LocationForm::class, ['location' => $this->mum->fresh()])->set('gstin', $gstin)->call('save');

    $good = gstinFor('27', 'ABCDE1234F', '2');
    $form(substr($good, 0, 14).($good[14] === 'A' ? 'B' : 'A'))->assertHasErrors('gstin');   // wrong check character
    $form(gstinFor('24', 'ABCDE1234F', '2'))->assertHasErrors('gstin');                  // Gujarat's number on a Maharashtra branch
    $form(gstinFor('27', 'ZZZZZ9999Z'))->assertHasErrors('gstin');                       // another business's PAN
    $form(gstinFor('27', 'ABCDE1234F', '2'))->assertHasNoErrors()->assertRedirect(route('masters.locations.index'));

    expect($this->mum->fresh()->gstin)->toBe(gstinFor('27', 'ABCDE1234F', '2'));
});
