<?php

namespace App\Modules\Calls\Http\Livewire\Concerns;

use App\Models\User;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallService;
use App\Modules\Calls\Support\PhoneNumber;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

/**
 * The "log a call" form, shared by My calls, the call list and the panel on a lead's page (calls/partials/log-form). It only gathers what was typed:
 * CallService decides everything (the number, the lead, the outcome against the direction, the talk time).
 */
trait LogsCalls
{
    public bool $logging = false;

    /** @var array<string, string> */
    public array $entry = [];

    /** What this form last did, said by the component itself (a panel inside another page must not print the page's flash). */
    #[Locked]
    public string $notice = '';

    public function openLog(string $phone = '', ?int $leadId = null, string $direction = 'outgoing'): void
    {
        Gate::authorize('create', PhoneCall::class);
        $this->resetErrorBag();
        $this->notice = '';

        $this->entry = [
            'direction' => array_key_exists($direction, PhoneCall::DIRECTIONS) ? $direction : 'outgoing',
            'outcome' => 'connected', 'channel' => 'sim', 'phone' => $phone,
            'started_at' => now()->format('Y-m-d\TH:i'), 'duration' => '', 'notes' => '',
            'lead_id' => $leadId === null ? '' : (string) $leadId,
        ];
        $this->logging = true;
    }

    public function cancelLog(): void
    {
        $this->logging = false;
        $this->resetErrorBag();
    }

    /** When the direction changes, keep the outcome one that direction can have. */
    public function updatedEntry(mixed $value, ?string $key = null): void
    {
        if ($key !== 'direction') {
            return;
        }

        $direction = $this->entry['direction'] ?? 'outgoing';

        if (! in_array($this->entry['outcome'] ?? '', PhoneCall::OUTCOMES_FOR[$direction] ?? [], true)) {
            $this->entry['outcome'] = 'connected';
        }
    }

    public function saveCall(CallService $calls): void
    {
        $this->resetErrorBag();
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $saved = $calls->log($this->entry, $user, 'manual', 'entry')['call'];

        $this->logging = false;
        $this->notice = 'Call with '.PhoneNumber::display($saved->phone).' recorded ('.strtolower($saved->label()).($saved->duration_seconds > 0 ? ', '.PhoneCall::talk($saved->duration_seconds) : '').').';
        $this->afterCallSaved($saved);
    }

    /** A component may refresh what it shows once a call is saved. */
    protected function afterCallSaved(PhoneCall $call): void {}
}
