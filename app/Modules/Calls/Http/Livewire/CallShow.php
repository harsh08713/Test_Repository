<?php

namespace App\Modules\Calls\Http\Livewire;

use App\Models\User;
use App\Modules\Calls\Models\CallCheck;
use App\Modules\Calls\Models\CallReview;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallAccess;
use App\Modules\Calls\Services\CallService;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\CRM\Services\LeadAccess;
use App\Modules\Shared\Support\AcceptedFiles;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/** One call: what happened, the lead (to someone who may open it), its recording (to who may listen) and its review against the company's checklist. */
#[Title('Call')]
class CallShow extends Component
{
    use WithFileUploads;

    #[Locked]
    public int $callId;

    /** @var TemporaryUploadedFile|null */
    public $recording = null;

    /** @var array<int|string, string> check id => rating */
    public array $ratings = [];

    public string $comments = '';

    #[Locked]
    public string $notice = '';

    public function mount(PhoneCall $call): void
    {
        Gate::authorize('view', $call);
        $this->callId = (int) $call->getKey();
    }

    public function keepRecording(CallService $calls): void
    {
        $this->resetErrorBag();
        $call = $this->callModel();

        if (! $this->recording instanceof TemporaryUploadedFile) {
            $this->addError('recording', 'Choose the recording first.');

            return;
        }

        try {
            $calls->addRecording($call, $this->recording, $this->actor());
        } catch (FieldRuleException $e) {
            $this->addError('recording', $e->getMessage());

            return;
        }

        $this->recording = null;
        $this->notice = 'The recording is kept with the call.';
    }

    public function saveReview(CallService $calls): void
    {
        $this->resetErrorBag();

        try {
            $review = $calls->review($this->callModel(), $this->ratings, $this->comments, $this->actor());
        } catch (FieldRuleException $e) {
            $this->addError('review', $e->getMessage());

            return;
        }

        $this->notice = 'Review saved: '.($review->score === null ? 'no check applied to this call' : 'score '.rtrim(rtrim((string) $review->score, '0'), '.').' out of 100').'.';
    }

    public function render(CallAccess $access, LeadAccess $leads): View
    {
        $call = $this->callModel()->load(['user:id,name', 'lead', 'review.reviewer:id,name', 'review.lines']);
        $me = $this->actor();

        return view('calls.show', [
            'phoneCall' => $call,
            'opensLead' => $call->lead !== null && isset($leads->openable($me, [$call->lead])[$call->lead->id]),
            'mayListen' => $access->mayListen($me, $call),
            'mayAddRecording' => $access->mayAddRecording($me, $call),
            'reviewProblem' => $call->review === null ? $access->reviewProblem($me, $call) : null,
            'checks' => CallCheck::query()->where('status', 'active')->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'weight']),
            'ratingsList' => CallReview::RATINGS,
            'playable' => $call->hasRecording() && in_array(strtolower(pathinfo((string) $call->recording_name, PATHINFO_EXTENSION)), AcceptedFiles::PLAYABLE_AUDIO, true),
            'acceptAudio' => AcceptedFiles::acceptAudio(),
        ]);
    }

    private function callModel(): PhoneCall
    {
        $call = PhoneCall::query()->findOrFail($this->callId);
        Gate::authorize('view', $call);

        return $call;
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
