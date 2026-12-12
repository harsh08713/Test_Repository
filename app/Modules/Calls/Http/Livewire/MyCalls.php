<?php

namespace App\Modules\Calls\Http\Livewire;

use App\Models\User;
use App\Modules\Calls\Http\Livewire\Concerns\LogsCalls;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallFigures;
use App\Modules\Calls\Services\CallSettings;
use App\Modules\CRM\Enums\FollowupStatus;
use App\Modules\CRM\Enums\LeadStage;
use App\Modules\CRM\Models\Followup;
use App\Modules\CRM\Models\Lead;
use App\Modules\CRM\Services\FollowupAgenda;
use App\Modules\CRM\Services\LeadAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A caller's desk: who to ring now. Missed calls nobody has got through to since (the call-back list), the call follow-ups due today or late, and the new
 * leads given to them that nobody has contacted — each with a button that dials the number on a phone and one that logs the call. Plus how today has gone.
 * It reads the same rules as the lists behind it (PhoneCall::scopeToReturn, FollowupAgenda, LeadAccess) and saves only through CallService.
 */
#[Title('My calls')]
class MyCalls extends Component
{
    use LogsCalls;

    public const LIMIT = 25;

    public function mount(): void
    {
        Gate::authorize('create', PhoneCall::class);
    }

    public function render(CallFigures $figures, LeadAccess $leads, FollowupAgenda $agenda, CallSettings $settings): View
    {
        $me = Auth::user();
        abort_unless($me instanceof User, 403);
        $now = now();
        $mine = [(int) $me->getKey()];

        $today = $figures->totals($figures->calls($me, $now->copy()->startOfDay(), $now->copy()->endOfDay(), $mine));

        $toReturn = PhoneCall::query()->where('user_id', $me->getKey())->toReturn($now, $settings->windowDays())
            ->with('lead')   // whole: LeadAccess reads the owner, the maker and the kind
            ->orderByDesc('started_at')->limit(self::LIMIT)->get();
        $openable = $leads->openable($me, $toReturn->pluck('lead')->filter()->all());

        $due = $agenda->query($me)->where('followups.assigned_to', $me->getKey())
            ->where('followups.status', FollowupStatus::Pending->value)->where('followups.type', 'call')
            ->where('followups.scheduled_at', '<=', $now->copy()->endOfDay())
            ->where('followups.subject_type', (new Lead)->getMorphClass())
            ->with('subject')->orderBy('followups.scheduled_at')->limit(self::LIMIT)->get()
            ->filter(fn (Followup $f) => $f->subject instanceof Lead)->values();

        $fresh = $leads->restrict(Lead::query(), $me)->where('leads.assigned_to', $me->getKey())->where('leads.stage', LeadStage::New->value)
            ->whereNull('leads.last_contacted_at')->orderBy('leads.created_at')->orderBy('leads.id')->limit(self::LIMIT)
            ->get(['leads.id', 'leads.lead_number', 'leads.name', 'leads.contact_person', 'leads.mobile', 'leads.city', 'leads.created_at']);

        return view('calls.mine', [
            'today' => $today,
            'toReturn' => $toReturn,
            'openable' => $openable,
            'due' => $due,
            'fresh' => $fresh,
            'windowDays' => $settings->windowDays(),
            'canCreateLead' => Gate::allows('create', Lead::class),
        ]);
    }
}
