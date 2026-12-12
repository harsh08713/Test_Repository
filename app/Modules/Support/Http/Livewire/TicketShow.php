<?php

namespace App\Modules\Support\Http\Livewire;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Shared\Models\ActivityLog;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketNote;
use App\Modules\Support\Services\TicketService;
use App\Modules\Workspace\Models\SlaClock;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One support ticket: what was reported and by whom, what it is about, the conversation (replies to the customer and internal notes, told apart), its SLA clocks, its history, and the
 * moves the person may make. Every action goes through `TicketService`, which asks the ticket's policy itself.
 */
#[Title('Support ticket')]
class TicketShow extends Component
{
    public const DIALOGS = ['assign', 'resolve', 'close', 'reopen', 'cancel'];

    #[Locked]
    public int $ticketId = 0;

    public string $noteBody = '';

    public string $noteVisibility = 'customer';

    #[Locked]
    public string $dialog = '';

    public string $ownerChoice = '';

    public string $dialogText = '';

    public function mount(Ticket $ticket): void
    {
        Gate::authorize('view', $ticket);
        $this->ticketId = $ticket->id;
    }

    private function ticket(): Ticket
    {
        $ticket = Ticket::query()->findOrFail($this->ticketId);
        Gate::authorize('view', $ticket);

        return $ticket;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    public function takeTicket(TicketService $service): void
    {
        $this->attempt(fn () => $service->take($this->ticket(), $this->user()), 'The ticket is yours.');
    }

    public function moveTicket(string $to, TicketService $service): void
    {
        $this->attempt(fn () => $service->move($this->ticket(), $to, null, $this->user()), 'The ticket is now “'.(Ticket::STATES[$to] ?? $to).'”.');
    }

    public function addNote(TicketService $service): void
    {
        if ($this->attempt(fn () => $service->reply($this->ticket(), $this->noteBody, $this->noteVisibility, $this->user()),
            $this->noteVisibility === 'customer' ? 'Reply recorded.' : 'Internal note added.', ['body' => 'noteBody', 'visibility' => 'noteVisibility'])) {
            $this->noteBody = '';
        }
    }

    public function openDialog(string $which): void
    {
        $this->dialog = in_array($which, self::DIALOGS, true) ? $which : '';
        $this->dialogText = '';
        $this->ownerChoice = (string) ($this->ticket()->owner_id ?? '');
        $this->resetErrorBag();
    }

    public function closeDialog(): void
    {
        $this->dialog = '';
        $this->resetErrorBag();
    }

    public function confirmDialog(TicketService $service): void
    {
        $ticket = $this->ticket();
        $user = $this->user();

        $done = match ($this->dialog) {
            'assign' => $this->attempt(fn () => $service->assign($ticket, ctype_digit($this->ownerChoice) ? (int) $this->ownerChoice : null, $this->dialogText, $user), 'Owner changed.', ['owner_id' => 'ownerChoice']),
            'resolve' => $this->attempt(fn () => $service->resolve($ticket, $this->dialogText, $user), 'The ticket is resolved.', ['resolution' => 'dialogText']),
            'close' => $this->attempt(fn () => $service->close($ticket, $this->dialogText, $user), 'The ticket is closed.'),
            'reopen' => $this->attempt(fn () => $service->reopen($ticket, $this->dialogText, $user), 'The ticket is open again.', ['reason' => 'dialogText']),
            'cancel' => $this->attempt(fn () => $service->cancel($ticket, $this->dialogText, $user), 'The ticket is cancelled.', ['reason' => 'dialogText']),
            default => false,
        };

        if ($done) {
            $this->dialog = '';
        }
    }

    /**
     * @param  array<string, string>  $fields  service field => property the error is shown under
     */
    private function attempt(Closure $call, string $done, array $fields = []): bool
    {
        $this->resetErrorBag();

        try {
            $call();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError($fields[$key] ?? 'ticket', $messages[0] ?? 'Check this.');
            }

            return false;
        } catch (FieldRuleException $e) {
            $this->addError('ticket', $e->getMessage());

            return false;
        } catch (AuthorizationException) {
            abort(403);
        }

        session()->flash('status', $done);

        return true;
    }

    public function render(TicketService $service): View
    {
        $ticket = Ticket::query()->with(['category:id,name', 'owner:id,name', 'creator:id,name', 'location:id,name', 'customer', 'order', 'invoice', 'lead', 'notes.author:id,name', 'notes.portalUser:id,name', 'history.actor:id,name', 'history.portalUser:id,name'])
            ->findOrFail($this->ticketId);
        Gate::authorize('view', $ticket);
        $user = $this->user();

        $owners = [];

        if (Gate::allows('assign', $ticket)) {
            $owners = User::query()->whereIn('id', DB::table('company_user')->where('company_id', $ticket->company_id)->select('user_id'))->where('is_active', true)->orderBy('name')
                ->get(['id', 'name'])->filter(fn (User $u) => $service->mayOwn((int) $u->id, $ticket))->pluck('name', 'id')->all();
        }

        $people = User::query()->whereIn('id', $ticket->history->where('event', 'owner')->flatMap(fn ($h) => [$h->from_value, $h->to_value])->filter()->map(fn ($v) => (int) $v)->unique()->all())
            ->pluck('name', 'id')->all();

        return view('support.show', [
            'ticket' => $ticket,
            'states' => Ticket::STATES, 'priorities' => Ticket::PRIORITIES, 'visibilities' => TicketNote::VISIBILITY,
            'moves' => Gate::allows('work', $ticket) ? Ticket::MOVES[$ticket->state] ?? [] : [],
            'canWork' => Gate::allows('work', $ticket),
            'canNote' => Gate::allows('note', $ticket),
            'canAssign' => Gate::allows('assign', $ticket),
            'canClose' => Gate::allows('close', $ticket),
            'canReopen' => Gate::allows('reopen', $ticket),
            'canTake' => Gate::allows('work', $ticket) && $ticket->owner_id === null,
            'canViewOrder' => $ticket->order !== null && Gate::allows('view', $ticket->order),
            'canViewInvoice' => $ticket->invoice !== null && Gate::allows('view', $ticket->invoice),
            'canViewLead' => $ticket->lead !== null && Gate::allows('view', $ticket->lead),
            'canViewCustomer' => $ticket->customer !== null && Gate::allows('view', $ticket->customer),
            'owners' => $owners,
            'people' => $people,
            'clocks' => SlaClock::query()->where('subject_type', 'ticket')->where('subject_id', $ticket->id)->orderBy('started_at')->get(),
            'audit' => Gate::allows('viewAudit', $ticket)
                ? ActivityLog::query()->with('causer')->where('subject_type', $ticket->getMorphClass())->where('subject_id', $ticket->id)->latest('id')->limit(30)->get()
                : collect(),
            'me' => $user->id,
        ]);
    }
}
