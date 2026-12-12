<?php

namespace App\Modules\Tenders\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Shared\Models\ActivityLog;
use App\Modules\Tenders\Enums\TenderStage;
use App\Modules\Tenders\Models\Tender;
use App\Modules\Tenders\Services\TenderService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One tender: the bid line by line, the papers, the money tied up in it, the other bidders, approval, and the moves from identified to won or lost. Every change
 * goes through TenderService, which checks it again.
 */
#[Title('Tender')]
class TenderShow extends Component
{
    #[Locked]
    public int $tenderId = 0;

    /** The stage being moved to ('' = no dialog open). */
    #[Locked]
    public string $moving = '';

    /** paid | refunded | forfeited | fee | '' */
    #[Locked]
    public string $emdAction = '';

    #[Locked]
    public bool $reopening = false;

    /** @var array<string, mixed> what the open dialog asks for */
    public array $step = [];

    /** @var array<string, string> */
    public array $emd = ['on' => '', 'reference' => '', 'valid_until' => '', 'note' => ''];

    public string $paper = '';

    public bool $paperRequired = true;

    /** @var array<string, mixed> */
    public array $bidder = ['name' => '', 'quoted_value' => '', 'rank' => '', 'qualified' => true, 'note' => ''];

    public string $reason = '';

    public function mount(Tender $tender): void
    {
        Gate::authorize('view', $tender);
        $this->tenderId = $tender->id;
    }

    #[Computed]
    public function tenderModel(): Tender
    {
        $tender = Tender::query()->with(['items.unit:id,code,name', 'location:id,name,code,state_code', 'owner:id,name', 'buyer:id,name', 'checklist.doer:id,name', 'bidders', 'stageHistory.user:id,name'])
            ->findOrFail($this->tenderId);
        Gate::authorize('view', $tender);

        return $tender;
    }

    #[On('approval-changed')]
    public function refreshAfterApproval(): void
    {
        unset($this->tenderModel);
    }

    // ---- moving the tender along ----------------------------------------------------------------------------------

    public function startMove(string $to): void
    {
        $tender = $this->tenderModel();
        Gate::authorize('work', $tender);
        $stage = TenderStage::tryFrom($to);

        if ($stage === null || ! $tender->stage->canMoveTo($stage)) {
            return;
        }

        $this->resetErrorBag();
        $this->moving = $stage->value;
        $this->step = [
            'note' => '', 'submitted_at' => now()->format('Y-m-d\TH:i'), 'our_rank' => '', 'l1_bidder' => '', 'l1_value' => '',
            'l1_rates' => $tender->items->mapWithKeys(fn ($l) => [(string) $l->id => ''])->all(),
            'award_reference' => '', 'award_date' => now()->toDateString(), 'award_value' => (string) $tender->bid_total, 'deliver_by' => '', 'pbg_amount' => '', 'pbg_valid_until' => '',
        ];
    }

    public function confirmMove(TenderService $service): void
    {
        $stage = TenderStage::tryFrom($this->moving);

        if ($stage === null) {
            return;
        }

        $tender = $this->tenderModel();
        Gate::authorize('work', $tender);
        $this->resetErrorBag();

        try {
            $service->move($tender, $stage, $this->step, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('step', $e->getMessage());

            return;
        }

        session()->flash('status', "The tender is now “{$stage->label()}”.");
        $this->redirectRoute('tenders.show', $this->tenderId, navigate: false);
    }

    // ---- the earnest money ----------------------------------------------------------------------------------------

    public function startEmd(string $action): void
    {
        $tender = $this->tenderModel();

        if (! in_array($action, ['paid', 'refunded', 'forfeited', 'fee'], true)) {
            return;
        }

        $action === 'fee' ? Gate::authorize('work', $tender) : Gate::authorize('recordEmd', $tender);
        $this->resetErrorBag();
        $this->emdAction = $action;
        $this->emd = ['on' => now()->toDateString(), 'reference' => '', 'valid_until' => '', 'note' => ''];
    }

    public function saveEmd(TenderService $service): void
    {
        $tender = $this->tenderModel();
        $this->emdAction === 'fee' ? Gate::authorize('work', $tender) : Gate::authorize('recordEmd', $tender);
        $this->resetErrorBag();

        try {
            $service->recordEmd($tender, $this->emdAction, $this->emd, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('emd', $e->getMessage());

            return;
        }

        session()->flash('status', match ($this->emdAction) {
            'paid' => 'The EMD is recorded as paid.', 'refunded' => 'The EMD is back.', 'forfeited' => 'The EMD is recorded as forfeited.', default => 'The tender fee is recorded as paid.',
        });
        $this->redirectRoute('tenders.show', $this->tenderId, navigate: false);
    }

    // ---- papers and competitors -----------------------------------------------------------------------------------

    public function tickPaper(int $lineId, TenderService $service): void
    {
        $tender = $this->tenderModel();
        Gate::authorize('work', $tender);
        $line = $tender->checklist->firstWhere('id', $lineId);

        if ($line === null) {
            return;
        }

        $this->run(fn () => $service->tick($tender, $lineId, ! $line->isDone(), Auth::user()));
    }

    public function toggleRequired(int $lineId, TenderService $service): void
    {
        $tender = $this->tenderModel();
        Gate::authorize('work', $tender);
        $line = $tender->checklist->firstWhere('id', $lineId);

        if ($line !== null) {
            $this->run(fn () => $service->setRequired($tender, $lineId, ! $line->required, Auth::user()));
        }
    }

    public function addPaper(TenderService $service): void
    {
        $tender = $this->tenderModel();
        Gate::authorize('work', $tender);

        if ($this->run(fn () => $service->addPaper($tender, $this->paper, $this->paperRequired, Auth::user()))) {
            $this->paper = '';
            $this->paperRequired = true;
        }
    }

    public function addBidder(TenderService $service): void
    {
        $tender = $this->tenderModel();
        Gate::authorize('work', $tender);

        if ($this->run(fn () => $service->addBidder($tender, $this->bidder, Auth::user()))) {
            $this->bidder = ['name' => '', 'quoted_value' => '', 'rank' => '', 'qualified' => true, 'note' => ''];
        }
    }

    public function removeBidder(int $bidderId, TenderService $service): void
    {
        $tender = $this->tenderModel();
        Gate::authorize('work', $tender);
        $this->run(fn () => $service->removeBidder($tender, $bidderId, Auth::user()));
    }

    // ---- re-opening an approved bid --------------------------------------------------------------------------------

    public function startReopen(): void
    {
        Gate::authorize('reopen', $this->tenderModel());
        $this->resetErrorBag();
        $this->reopening = true;
        $this->reason = '';
    }

    public function confirmReopen(TenderService $service): void
    {
        $tender = $this->tenderModel();
        Gate::authorize('reopen', $tender);
        $this->resetErrorBag();

        try {
            $service->reopen($tender, $this->reason, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('step', $e->getMessage());
            $this->reopening = false;

            return;
        }

        session()->flash('status', 'The bid is open for changes again: change it and send it for approval once more.');
        $this->redirectRoute('tenders.show', $this->tenderId, navigate: false);
    }

    public function dismiss(): void
    {
        $this->moving = '';
        $this->emdAction = '';
        $this->reopening = false;
        $this->resetErrorBag();
    }

    /** Run a small change in place; say what went wrong instead of throwing. */
    private function run(callable $change): bool
    {
        $this->resetErrorBag();

        try {
            $change();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return false;
        } catch (FieldRuleException $e) {
            $this->addError('work', $e->getMessage());

            return false;
        }

        unset($this->tenderModel);

        return true;
    }

    public function render(): View
    {
        $tender = $this->tenderModel();
        $canWork = Gate::allows('work', $tender);

        return view('tenders.tender-show', [
            'tender' => $tender,
            'canEdit' => Gate::allows('update', $tender),
            'canWork' => $canWork,
            'canEmd' => Gate::allows('recordEmd', $tender),
            'canReopen' => Gate::allows('reopen', $tender),
            'moves' => $canWork && ! $tender->isPendingApproval() ? $tender->stage->next() : [],
            'papersMissing' => $tender->checklist->where('required', true)->whereNull('done_at')->count(),
            'history' => Gate::allows('viewAudit', $tender)
                ? ActivityLog::query()->with('causer')->where('subject_type', $tender->getMorphClass())->where('subject_id', $tender->id)->latest('id')->limit(40)->get()
                : collect(),
        ]);
    }
}
