<?php

namespace App\Modules\InstalledBase\Http\Livewire;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\InstalledBase\Services\UpgradeOfferService;
use App\Modules\Shared\Models\ActivityLog;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

/** One upgrade offer: the new machines, the buyback, the net payable, approval, sending, the customer's answer, collecting the old machines and the enquiry made from it. */
#[Title('Upgrade offer')]
class OfferShow extends Component
{
    #[Locked]
    public int $offerId = 0;

    /** '' | accept | decline | cancel */
    #[Locked]
    public string $answering = '';

    #[Locked]
    public int $collecting = 0;

    public string $note = '';

    public string $collectedOn = '';

    public bool $makeEnquiry = true;

    public function mount(UpgradeOffer $offer): void
    {
        Gate::authorize('view', $offer);
        $this->offerId = $offer->id;
    }

    #[Computed]
    public function offerModel(): UpgradeOffer
    {
        $offer = UpgradeOffer::query()->with(['items.unit:id,code', 'buybacks', 'location:id,name', 'owner:id,name', 'lead'])->findOrFail($this->offerId);   // the whole lead: a policy reads it
        Gate::authorize('view', $offer);

        return $offer;
    }

    #[On('approval-changed')]
    public function refreshAfterApproval(): void
    {
        unset($this->offerModel);
    }

    public function sendOffer(UpgradeOfferService $service): void
    {
        $offer = $this->offerModel();
        Gate::authorize('work', $offer);
        $this->act(fn () => $service->send($offer, Auth::user()), 'The offer is recorded as sent. Download the PDF to give it to the customer.');
    }

    public function startAnswer(string $what): void
    {
        Gate::authorize('work', $this->offerModel());

        if (in_array($what, ['accept', 'decline', 'cancel'], true)) {
            $this->answering = $what;
            $this->note = '';
            $this->makeEnquiry = Auth::user()->can('lead.create');
            $this->resetErrorBag();
        }
    }

    public function confirmAnswer(UpgradeOfferService $service): void
    {
        $offer = $this->offerModel();
        Gate::authorize('work', $offer);
        $user = Auth::user();

        $done = $this->act(fn () => match ($this->answering) {
            'accept' => $service->accept($offer, $this->note, $user),
            'decline' => $service->decline($offer, $this->note, $user),
            'cancel' => $service->cancel($offer, $this->note, $user),
            default => null,
        }, match ($this->answering) {
            'accept' => 'The offer is accepted. Collect the old machines when the new ones are installed.',
            'decline' => 'The offer is declined; its machines may go on another offer.',
            default => 'The offer is cancelled; its machines may go on another offer.',
        }, redirect: false);

        if ($done && $this->answering === 'accept' && $this->makeEnquiry) {
            try {
                $service->makeEnquiry($offer->fresh(), $user);
                session()->flash('status', 'The offer is accepted and an enquiry is made for the sales team.');
            } catch (ValidationException|FieldRuleException $e) {
                session()->flash('status', 'The offer is accepted, but the enquiry could not be made: '.($e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage()));
            }
        }

        if ($done) {
            $this->redirectRoute('installed-base.offers.show', $this->offerId, navigate: false);
        }
    }

    public function enquiry(UpgradeOfferService $service): void
    {
        $offer = $this->offerModel();
        Gate::authorize('work', $offer);
        $this->act(fn () => $service->makeEnquiry($offer, Auth::user()), 'An enquiry is made for the sales team.');
    }

    public function startCollect(int $buybackId): void
    {
        Gate::authorize('work', $this->offerModel());
        $this->collecting = $buybackId;
        $this->collectedOn = now()->toDateString();
        $this->note = '';
        $this->resetErrorBag();
    }

    public function confirmCollect(UpgradeOfferService $service): void
    {
        $offer = $this->offerModel();
        Gate::authorize('work', $offer);
        $this->act(fn () => $service->collect($offer, $this->collecting, $this->collectedOn, $this->note, Auth::user()), 'The old machine is collected and recorded as bought back.');
    }

    public function dismiss(): void
    {
        $this->answering = '';
        $this->collecting = 0;
        $this->resetErrorBag();
    }

    private function act(callable $change, string $message, bool $redirect = true): bool
    {
        $this->resetErrorBag();

        try {
            $change();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return false;
        } catch (FieldRuleException $e) {
            $this->addError('work', $e->getMessage());
            $this->answering = '';
            $this->collecting = 0;

            return false;
        }

        session()->flash('status', $message);

        if ($redirect) {
            $this->redirectRoute('installed-base.offers.show', $this->offerId, navigate: false);
        }

        return true;
    }

    public function render(): View
    {
        $offer = $this->offerModel();
        $canWork = Gate::allows('work', $offer);

        return view('installed-base.offer-show', [
            'offer' => $offer,
            'canEdit' => Gate::allows('update', $offer),
            'canWork' => $canWork,
            'leadVisible' => $offer->lead !== null && Gate::allows('view', $offer->lead),
            'history' => Gate::allows('viewAudit', $offer)
                ? ActivityLog::query()->with('causer')->where('subject_type', $offer->getMorphClass())->where('subject_id', $offer->id)->latest('id')->limit(30)->get()
                : collect(),
        ]);
    }
}
