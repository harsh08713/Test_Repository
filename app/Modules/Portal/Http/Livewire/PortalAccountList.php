<?php

namespace App\Modules\Portal\Http\Livewire;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Services\PortalAccountService;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Staff: the company's customer portal accounts — who has access to which customer, where each stands — and inviting someone (`portal_account.create`). */
#[Title('Customer portal')]
class PortalAccountList extends Component
{
    use WithPagination;

    #[Url(as: 'state')]
    public string $stateFilter = '';

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'customer')]
    public string $customerId = '';

    public bool $inviting = false;

    public string $customerSearch = '';

    public string $name = '';

    public string $email = '';

    public string $mobile = '';

    public string $locationId = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', PortalUser::class);

        if ($this->customerId !== '' && Gate::allows('create', PortalUser::class)) {
            $this->inviting = true;
        }

        $branches = $this->branches();

        if (count($branches) === 1) {
            $this->locationId = (string) array_key_first($branches);
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStateFilter(): void
    {
        $this->resetPage();
    }

    public function startInvite(): void
    {
        Gate::authorize('create', PortalUser::class);
        $this->inviting = true;
    }

    public function cancelInvite(): void
    {
        $this->inviting = false;
        $this->resetErrorBag();
    }

    public function invite(PortalAccountService $service): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $this->resetErrorBag();

        try {
            $result = $service->invite(['customer_ledger_id' => $this->customerId, 'location_id' => $this->locationId, 'name' => $this->name, 'email' => $this->email, 'mobile' => $this->mobile], $user);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('email', $e->getMessage());

            return;
        } catch (AuthorizationException) {
            abort(403);
        }

        session()->flash('status', $result['mailed']
            ? "Invitation e-mailed to {$result['account']->email}. The link works for ".app(SettingsService::class)->get('portal.invite_days').' days.'
            : 'The account is saved, but the invitation e-mail could not be sent. Check the mail settings, then press “Send the invitation again” on the account.');

        $this->redirectRoute('portal-accounts.show', $result['account']->id, navigate: true);
    }

    /** @return array<int, string> */
    private function branches(): array
    {
        $user = Auth::user();
        $tenant = app(TenantContext::class);
        $reach = $user instanceof User ? $tenant->accessibleLocationIdsFor($user, (int) $tenant->activeCompanyId()) : [];

        return Location::query()->where('status', 'active')->when($reach !== null, fn ($q) => $q->whereIn('id', $reach))->orderBy('name')->pluck('name', 'id')->all();
    }

    public function render(LedgerLookup $ledgers, SettingsService $settings): View
    {
        $companyId = (int) app(TenantContext::class)->activeCompanyId();
        $like = '%'.addcslashes(trim($this->search), '%_\\').'%';

        $accounts = PortalUser::query()->forCompany($companyId)
            ->with(['customer:id,name', 'location:id,name'])
            ->when($this->stateFilter !== '' && array_key_exists($this->stateFilter, PortalUser::STATES), fn ($q) => $q->where('state', $this->stateFilter))
            ->when(is_numeric($this->customerId), fn ($q) => $q->where('customer_ledger_id', (int) $this->customerId))
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like))))
            ->orderBy('name')->orderBy('id')
            ->paginate(25);

        $customers = $this->inviting ? $ledgers->search(LedgerType::Customer, $this->customerSearch, 50) : collect();
        $chosen = is_numeric($this->customerId) ? $ledgers->usable((int) $this->customerId, LedgerType::Customer) : null;

        if ($chosen !== null && ! $customers->contains('id', $chosen->id)) {
            $customers->prepend($chosen);
        }

        return view('portal-admin.list', [
            'accounts' => $accounts,
            'states' => PortalUser::STATES,
            'enabled' => (bool) $settings->get('portal.enabled'),
            'canInvite' => Gate::allows('create', PortalUser::class),
            'customers' => $customers,
            'chosenName' => $chosen?->name,
            'branchOptions' => $this->inviting ? $this->branches() : [],
        ]);
    }
}
