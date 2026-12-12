<?php

namespace App\Modules\Calls\Http\Livewire;

use App\Models\User;
use App\Modules\Calls\Http\Livewire\Concerns\LogsCalls;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallAccess;
use App\Modules\CRM\Enums\LeadStage;
use App\Modules\CRM\Models\Lead;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Calls on a lead's page: dial the lead, log the call, and the calls with the lead that the viewer may see. Embedded in another page, so it says what it
 * did itself and never prints the page's flash (see the gotcha in CLAUDE.md).
 */
class LeadCallsPanel extends Component
{
    use LogsCalls;

    #[Locked]
    public int $leadId;

    public function mount(int $leadId): void
    {
        $this->leadId = $leadId;
        Gate::authorize('view', $this->lead());
    }

    /** Was the lead still New when the form was opened? */
    #[Locked]
    public bool $wasNew = false;

    public function logForLead(): void
    {
        $lead = $this->lead();
        $this->wasNew = $lead->stage === LeadStage::New;
        $this->openLog((string) ($lead->mobile ?? ''), (int) $lead->getKey());
    }

    /** A call that got through moves a new lead to Contacted: load the page again so its stage and advice are current, and say so there. */
    protected function afterCallSaved(PhoneCall $call): void
    {
        if ($this->wasNew && $call->isConnected() && (int) $call->lead_id === $this->leadId && $this->lead()->stage === LeadStage::Contacted) {
            session()->flash('status', $this->notice.' The lead is now Contacted.');
            $this->redirectRoute('crm.leads.show', $this->leadId, navigate: true);
        }
    }

    public function render(CallAccess $access): View
    {
        $me = Auth::user();
        abort_unless($me instanceof User, 403);
        $lead = $this->lead();

        $calls = $me->can('phone_call.view')
            ? $access->restrict(PhoneCall::query(), $me)->where('phone_calls.lead_id', $lead->getKey())->with('user:id,name')
                ->orderByDesc('started_at')->orderByDesc('id')->limit(10)->get()
            : collect();

        return view('calls.lead-panel', [
            'lead' => $lead,
            'calls' => $calls,
            'canLog' => Gate::allows('create', PhoneCall::class) && $lead->isOpen(),
            'canSee' => $me->can('phone_call.view'),
        ]);
    }

    private function lead(): Lead
    {
        return Lead::query()->findOrFail($this->leadId);
    }
}
