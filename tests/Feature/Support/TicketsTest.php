<?php

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Tenancy\TenantContext;
use App\Modules\Support\Http\Livewire\TicketForm;
use App\Modules\Support\Http\Livewire\TicketList;
use App\Modules\Support\Http\Livewire\TicketShow;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketCategory;
use App\Modules\Support\Models\TicketHistory;
use App\Modules\Support\Models\TicketNote;
use App\Modules\Support\Services\TicketService;
use App\Modules\Workspace\Http\Livewire\Customer360Page;
use App\Modules\Workspace\Models\SlaBreach;
use App\Modules\Workspace\Models\SlaClock;
use App\Modules\Workspace\Models\SlaPolicy;
use App\Modules\Workspace\Notifications\SlaBreachedNotification;
use App\Modules\Workspace\Services\SlaSweep;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * T1: support tickets. A customer of the Ahmedabad branch reports a fault. Two tele-callers work the Ahmedabad desk, a third works Mumbai; the sales manager assigns; a salesperson may raise a
 * ticket and leave an internal note but not answer the customer. Service levels: a first reply within 60 minutes, a high-priority ticket resolved within 8 hours.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');   // a Monday
    Notification::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);
    $this->mum = makeLocation($this->acme, 'MUM', ['state_code' => '27']);

    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->tele = makeUser(['Tele-caller'], [$this->acme], [$this->ahd]);
    $this->tele2 = makeUser(['Tele-caller'], [$this->acme], [$this->ahd]);
    $this->mumTele = makeUser(['Tele-caller'], [$this->acme], [$this->mum]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    makeTeam($this->acme, $this->manager, [$this->tele, $this->tele2]);

    $this->customer = makeCustomer($this->acme, 'Shree Ganesh Industries', ['email' => 'service@ganesh.example', 'phone' => '07922223333']);
    $this->complaint = TicketCategory::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->acme->id)->where('code', 'COMPLAINT')->sole();   // starts at high

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };
    $this->input = fn (array $over = []) => ['location_id' => (string) $this->ahd->id, 'customer_ledger_id' => (string) $this->customer->id, 'category_id' => (string) $this->complaint->id,
        'priority' => '', 'subject' => 'Gearbox noisy after installation', 'description' => 'The customer says the gearbox on line 2 has been noisy since Friday.', ...$over];
    $this->service = fn (callable $call, $by) => ($this->do)(function () use ($call, $by) {
        ($this->as)($by);

        return $call(app(TicketService::class), $by);
    });
    $this->raise = fn (array $over = [], $by = null) => ($this->service)(fn ($s, $u) => $s->create(($this->input)($over), $u), $by ?? $this->tele);
});

afterEach(fn () => Carbon::setTestNow());

// ---- raising ----------------------------------------------------------------------------------------------------------------------------------

it('raises a numbered ticket for an approved customer, at its category’s priority, with the customer’s contact', function () {
    $ticket = ($this->raise)();

    expect($ticket->ticket_number)->toStartWith('TK/AHD/')->and($ticket->state)->toBe('open')->and($ticket->priority)->toBe('high')
        ->and($ticket->party_name)->toBe('Shree Ganesh Industries')->and($ticket->contact_email)->toBe('service@ganesh.example')->and($ticket->contact_phone)->toBe('07922223333')
        ->and($ticket->owner_id)->toBeNull()                                                                     // waits in the queue
        ->and(TicketHistory::withoutGlobalScopes(Tenancy::SCOPES)->where('ticket_id', $ticket->id)->pluck('to_value')->all())->toBe(['open']);

    // a supplier is not a customer; nothing about the ticket may be left out
    $supplier = makeLedger($this->acme, makeUser(['Accounts User'], [$this->acme]), 'supplier', ['ledger' => ['name' => 'Bolt Traders']], true);
    $errors = fn (array $over) => (function () use ($over) {
        try {
            ($this->raise)($over);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    })();

    expect($errors(['customer_ledger_id' => (string) $supplier->id]))->toBe(['customer_ledger_id'])
        ->and($errors(['subject' => 'x', 'description' => '']))->toBe(['subject', 'description'])
        ->and($errors(['location_id' => (string) $this->mum->id]))->toBe(['location_id'])                          // not a branch the tele-caller works in
        ->and($errors(['owner_id' => (string) $this->tele2->id]))->toBe(['owner_id']);                             // only an assigner gives tickets to others
});

// ---- who works it --------------------------------------------------------------------------------------------------------------------------------

it('lets anyone at the desk take an unassigned ticket, keeps it theirs, and lets the manager give it to someone who works that branch', function () {
    $ticket = ($this->raise)();
    $taken = ($this->service)(fn ($s, $u) => $s->take($ticket, $u), $this->tele);

    expect($taken->owner_id)->toBe($this->tele->id)
        ->and(fn () => ($this->service)(fn ($s, $u) => $s->take($taken, $u), $this->tele2))->toThrow(AuthorizationException::class)        // somebody has it
        ->and(fn () => ($this->service)(fn ($s, $u) => $s->move($taken, 'in_progress', null, $u), $this->tele2))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->service)(fn ($s, $u) => $s->assign($taken, $this->tele2->id, null, $u), $this->tele))->toThrow(AuthorizationException::class)   // no right to assign
        ->and(fn () => ($this->service)(fn ($s, $u) => $s->assign($taken, $this->mumTele->id, null, $u), $this->manager))->toThrow(ValidationException::class)  // works Mumbai only
        ->and(fn () => ($this->service)(fn ($s, $u) => $s->assign($taken, $this->bde->id, null, $u), $this->manager))->toThrow(ValidationException::class);     // cannot work tickets

    $given = ($this->service)(fn ($s, $u) => $s->assign($taken, $this->tele2->id, 'Speaks Gujarati', $u), $this->manager);

    expect($given->owner_id)->toBe($this->tele2->id)
        ->and(TicketHistory::withoutGlobalScopes(Tenancy::SCOPES)->where('ticket_id', $ticket->id)->where('event', 'owner')->pluck('note')->all())->toBe([null, 'Speaks Gujarati']);
});

it('moves a ticket only along its path, asks for a resolution, reopens with a reason, and keeps a closed one as it is', function () {
    $ticket = ($this->service)(fn ($s, $u) => $s->take(($this->raise)(), $u), $this->tele);
    $move = fn (string $to) => ($this->service)(fn ($s, $u) => $s->move($ticket->fresh(), $to, null, $u), $this->tele);

    expect($move('in_progress')->state)->toBe('in_progress')->and($move('waiting_customer')->state)->toBe('waiting_customer')
        ->and(fn () => $move('open'))->toThrow(FieldRuleException::class)                                         // waiting → open is not a step
        ->and($move('in_progress')->state)->toBe('in_progress')
        ->and(fn () => ($this->service)(fn ($s, $u) => $s->resolve($ticket->fresh(), 'Done', $u), $this->tele))->toThrow(ValidationException::class);

    $resolved = ($this->service)(fn ($s, $u) => $s->resolve($ticket->fresh(), 'Replaced the worn bearing; noise gone on test run.', $u), $this->tele);
    expect($resolved->state)->toBe('resolved')->and($resolved->resolved_by)->toBe($this->tele->id)->and($resolved->first_responded_at)->not->toBeNull();   // resolving answers the customer

    $reopened = ($this->service)(fn ($s, $u) => $s->reopen($resolved, 'Noise is back', $u), $this->tele);
    expect($reopened->state)->toBe('open')->and($reopened->resolved_at)->toBeNull()->and($reopened->reopened_at)->not->toBeNull();

    ($this->service)(fn ($s, $u) => $s->resolve($reopened, 'Replaced the coupling as well; checked twice.', $u), $this->tele);
    $closed = ($this->service)(fn ($s, $u) => $s->close($ticket->fresh(), 'Customer confirmed', $u), $this->tele);

    expect($closed->state)->toBe('closed')
        ->and(fn () => ($this->service)(fn ($s, $u) => $s->reply($closed, 'Hello', 'internal', $u), $this->tele))->toThrow(FieldRuleException::class)
        ->and(fn () => $closed->forceFill(['subject' => 'x'])->save())->toThrow(LogicException::class)
        ->and(fn () => $closed->delete())->toThrow(LogicException::class)
        ->and(TicketHistory::withoutGlobalScopes(Tenancy::SCOPES)->where('ticket_id', $ticket->id)->where('event', 'state')->pluck('to_value')->all())
        ->toBe(['open', 'in_progress', 'waiting_customer', 'in_progress', 'resolved', 'open', 'resolved', 'closed']);
});

// ---- the conversation ----------------------------------------------------------------------------------------------------------------------------

it('keeps replies to the customer apart from internal notes; the first reply is the first response', function () {
    $ticket = ($this->service)(fn ($s, $u) => $s->take(($this->raise)([], $this->bde), $u), $this->tele);   // a salesperson raised it, the desk took it

    // the salesperson may leave an internal note, not answer the customer
    ($this->service)(fn ($s, $u) => $s->reply($ticket, 'Customer is touchy about this one — they had the same in March.', 'internal', $u), $this->bde);
    expect(fn () => ($this->service)(fn ($s, $u) => $s->reply($ticket->fresh(), 'We are on it', 'customer', $u), $this->bde))->toThrow(AuthorizationException::class)
        ->and($ticket->fresh()->first_responded_at)->toBeNull();

    Carbon::setTestNow('2026-10-12 09:50:00');
    ($this->service)(fn ($s, $u) => $s->reply($ticket->fresh(), 'An engineer will visit tomorrow at 10.', 'customer', $u), $this->tele);
    Carbon::setTestNow('2026-10-12 11:00:00');
    ($this->service)(fn ($s, $u) => $s->reply($ticket->fresh(), 'Confirmed the visit.', 'customer', $u), $this->tele);

    $notes = TicketNote::withoutGlobalScopes(Tenancy::SCOPES)->where('ticket_id', $ticket->id)->orderBy('id')->get();

    expect($ticket->fresh()->first_responded_at->format('H:i'))->toBe('09:50')
        ->and($notes->pluck('visibility')->all())->toBe(['internal', 'customer', 'customer'])
        ->and(fn () => $notes->first()->forceFill(['body' => 'edited'])->save())->toThrow(LogicException::class);
});

// ---- service levels ------------------------------------------------------------------------------------------------------------------------------

it('times the first reply and the resolution, settles them from what happened, and logs and tells a missed one once', function () {
    $policy = fn (string $kind, int $minutes, ?string $priority = null) => ($this->do)(function () use ($kind, $minutes, $priority) {
        $p = new SlaPolicy;
        $p->fill(['name' => $kind, 'kind' => $kind, 'target_minutes' => $minutes, 'priority' => $priority, 'business_hours' => false, 'escalate_to_manager' => true])->save();
        $p->forceFill(['created_at' => now()->subDay()])->saveQuietly();
    });
    $policy('ticket_response', 60);
    $policy('ticket_resolution', 480, 'high');
    $sweep = fn () => ($this->do)(fn () => app(SlaSweep::class)->run());

    $ticket = ($this->service)(fn ($s, $u) => $s->take(($this->raise)(), $u), $this->tele);
    $low = ($this->raise)(['priority' => 'low', 'subject' => 'Copy of the manual']);                       // no resolution policy for low

    $sweep();
    $clocks = fn () => SlaClock::query()->where('subject_type', 'ticket')->orderBy('id')->get();
    expect($clocks()->map(fn ($c) => [$c->subject_id, $c->kind->value])->all())->toBe([[$ticket->id, 'ticket_response'], [$ticket->id, 'ticket_resolution'], [$low->id, 'ticket_response']]);

    // replied at 10:15 (in time); the low one is never answered and runs out at 10:30
    Carbon::setTestNow('2026-10-12 10:15:00');
    ($this->service)(fn ($s, $u) => $s->reply($ticket->fresh(), 'Engineer booked.', 'customer', $u), $this->tele);
    Carbon::setTestNow('2026-10-12 10:45:00');
    $sweep();
    $sweep();

    $byKind = fn () => $clocks()->keyBy(fn ($c) => $c->subject_id.':'.$c->kind->value);
    expect($byKind()[$ticket->id.':ticket_response']->state)->toBe('met')
        ->and($byKind()[$low->id.':ticket_response']->breached_at)->not->toBeNull()
        ->and(SlaBreach::query()->where('subject_type', 'ticket')->count())->toBe(1);
    Notification::assertNothingSentTo($this->tele);                                                         // the missed one has no owner: logged, told to nobody

    // resolved at 15:00 (inside 8 hours), opened again at 16:00: the first clock is met, a new one runs from the reopening
    Carbon::setTestNow('2026-10-12 15:00:00');
    ($this->service)(fn ($s, $u) => $s->resolve($ticket->fresh(), 'Bearing replaced and tested.', $u), $this->tele);
    Carbon::setTestNow('2026-10-12 16:00:00');
    ($this->service)(fn ($s, $u) => $s->reopen($ticket->fresh(), 'Noise again', $u), $this->tele);
    $sweep();

    $resolution = $clocks()->where('subject_id', $ticket->id)->where('kind.value', 'ticket_resolution')->values();
    expect($resolution->pluck('state')->all())->toBe(['met', 'running'])->and($resolution[1]->started_at->format('H:i'))->toBe('16:00');

    // not resolved by midnight: missed, the owner and the team's manager told once
    Carbon::setTestNow('2026-10-13 00:30:00');
    $sweep();
    $sweep();

    Notification::assertSentToTimes($this->tele, SlaBreachedNotification::class, 1);
    Notification::assertSentToTimes($this->manager, SlaBreachedNotification::class, 1);

    // cancelling stops what still runs
    ($this->service)(fn ($s, $u) => $s->cancel($ticket->fresh(), 'Customer replaced the machine', $u), $this->tele);
    $sweep();
    expect($clocks()->where('subject_id', $ticket->id)->where('state', 'running')->count())->toBe(0)
        ->and($clocks()->where('subject_id', $ticket->id)->last()->stop_reason)->toBe('cancelled');
});

// ---- screens, report, Customer 360 -------------------------------------------------------------------------------------------------------------

it('lists the tickets of the person’s branches, raises one from the form, and works it from its page', function () {
    $mumTicket = ($this->raise)(['location_id' => (string) $this->mum->id, 'subject' => 'Mumbai fault'], $this->mumTele);

    Livewire::actingAs($this->tele)->test(TicketForm::class)
        ->set('t.customer_ledger_id', (string) $this->customer->id)->set('t.category_id', (string) $this->complaint->id)->assertSet('t.priority', 'high')
        ->set('t.subject', 'Motor trips on start')->set('t.description', 'Trips the breaker every morning.')->set('takeIt', true)
        ->call('save')->assertHasNoErrors()->assertRedirect();

    $mine = Ticket::withoutGlobalScopes(Tenancy::SCOPES)->where('subject', 'Motor trips on start')->sole();
    expect($mine->owner_id)->toBe($this->tele->id);

    Livewire::actingAs($this->tele)->test(TicketList::class)->assertSeeHtml('wire:key="tk-'.$mine->id.'"')->assertDontSeeHtml('wire:key="tk-'.$mumTicket->id.'"');
    $this->actingAs($this->tele)->get(route('support.tickets.show', $mumTicket->id))->assertNotFound();      // another branch's ticket

    Livewire::actingAs($this->tele)->test(TicketShow::class, ['ticket' => $mine])->assertOk()
        ->call('moveTicket', 'in_progress')->assertHasNoErrors()->assertSee('Being worked on')
        ->set('noteVisibility', 'customer')->set('noteBody', 'Electrician on the way.')->call('addNote')->assertHasNoErrors()->assertSee('Electrician on the way.');

    // the other tele-caller may read it and leave an internal note, not work it
    Livewire::actingAs($this->tele2)->test(TicketShow::class, ['ticket' => $mine->fresh()])->assertOk()->assertSee('Electrician on the way.')->assertDontSee('Resolve…')
        ->set('noteVisibility', 'internal')->set('noteBody', 'Same fault at their Vatva plant last year.')->call('addNote')->assertHasNoErrors();
    Livewire::actingAs($this->tele2)->test(TicketShow::class, ['ticket' => $mine->fresh()])->call('moveTicket', 'waiting_customer')->assertForbidden();

    Livewire::actingAs($this->tele)->test(TicketShow::class, ['ticket' => $mine->fresh()])
        ->call('openDialog', 'resolve')->set('dialogText', 'short')->call('confirmDialog')->assertHasErrors('dialogText')
        ->set('dialogText', 'Loose terminal tightened; motor starts cleanly.')->call('confirmDialog')->assertHasNoErrors()->assertSee('Loose terminal tightened');
});

it('reports tickets with their reply and resolution times, and shows them on the customer’s 360 page', function () {
    $ticket = ($this->service)(fn ($s, $u) => $s->take(($this->raise)(), $u), $this->tele);
    Carbon::setTestNow('2026-10-12 11:00:00');
    ($this->service)(fn ($s, $u) => $s->reply($ticket->fresh(), 'On it.', 'customer', $u), $this->tele);
    Carbon::setTestNow('2026-10-12 13:30:00');
    ($this->service)(fn ($s, $u) => $s->resolve($ticket->fresh(), 'Replaced the bearing and tested it.', $u), $this->tele);

    $rows = ($this->do)(function () {
        ($this->as)($this->manager);
        $report = app(ReportCatalog::class)->find('ticket-register');

        return collect(iterator_to_array($report->rows(ReportInput::resolve($report, ['from' => '2026-10-01', 'to' => '2026-10-31'], $this->manager), $this->manager), false));
    });

    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['ticket_number' => $ticket->ticket_number, 'state_label' => 'Resolved', 'owner_name' => $this->tele->name, 'reply_hours' => '1.5',
        'resolve_hours' => '4.0', 'sla_missed' => 'No']);

    Livewire::actingAs($this->manager)->test(Customer360Page::class, ['customer' => $this->customer->id])
        ->assertOk()->assertSee($ticket->ticket_number)->assertSee('Support tickets');
});
