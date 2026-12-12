<?php

namespace App\Modules\Portal\Http\Livewire;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Portal\Models\PortalEvent;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Services\PortalAccountService;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Staff: one customer portal account — who it is for, where it stands, everything it did (`portal_events`) — and, with `portal_account.edit` at its branch,
 * sending the invitation again, changing the name / mobile / branch, revoking access and opening it again. The link itself is never shown here.
 */
#[Title('Portal account')]
class PortalAccountShow extends Component
{
    #[Locked]
    public int $accountId;

    public bool $editing = false;

    public string $name = '';

    public string $mobile = '';

    public string $locationId = '';

    public bool $revoking = false;

    public string $reason = '';

    public function mount(int $account): void
    {
        $model = $this->model($account);
        Gate::authorize('view', $model);
        $this->accountId = $model->id;
    }

    public function resendInvitation(PortalAccountService $service): void
    {
        $this->act(fn (User $u) => $service->resendInvitation($this->model(), $u)
            ? 'A new invitation is e-mailed; the earlier link no longer works.'
            : 'The invitation e-mail could not be sent. Check the mail settings and try again.');
    }

    public function startEditing(): void
    {
        $model = $this->model();
        Gate::authorize('manage', $model);
        $this->name = $model->name;
        $this->mobile = (string) $model->mobile;
        $this->locationId = (string) $model->location_id;
        $this->editing = true;
    }

    public function cancelEditing(): void
    {
        $this->editing = false;
        $this->resetErrorBag();
    }

    public function saveDetails(PortalAccountService $service): void
    {
        $this->act(function (User $u) use ($service) {
            $service->update($this->model(), ['name' => $this->name, 'mobile' => $this->mobile, 'location_id' => $this->locationId], $u);
            $this->editing = false;

            return 'Saved.';
        });
    }

    public function startRevoking(): void
    {
        Gate::authorize('manage', $this->model());
        $this->revoking = true;
    }

    public function cancelRevoking(): void
    {
        $this->revoking = false;
        $this->reason = '';
        $this->resetErrorBag();
    }

    public function revokeAccess(PortalAccountService $service): void
    {
        $this->act(function (User $u) use ($service) {
            $service->revoke($this->model(), $this->reason, $u);
            $this->revoking = false;
            $this->reason = '';

            return 'Access revoked. If they are signed in, the portal signs them out at their next click.';
        });
    }

    public function reopenAccess(PortalAccountService $service): void
    {
        $this->act(fn (User $u) => $service->reopen($this->model(), $u)['mailed']
            ? 'Access is open again: a new invitation is e-mailed, and they choose a new password.'
            : 'Access is open again, but the invitation e-mail could not be sent. Check the mail settings and send it again.');
    }

    /** @param  Closure(User): string  $work */
    private function act(Closure $work): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $this->resetErrorBag();

        try {
            session()->flash('status', $work($user));
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
        } catch (FieldRuleException $e) {
            $this->addError('action', $e->getMessage());
        } catch (AuthorizationException) {
            abort(403);
        }
    }

    private function model(?int $id = null): PortalUser
    {
        return PortalUser::query()->forCompany((int) app(TenantContext::class)->activeCompanyId())->findOrFail($id ?? $this->accountId);
    }

    public function render(TenantContext $tenant): View
    {
        $account = $this->model()->load(['customer:id,name', 'location:id,name', 'inviter:id,name', 'revoker:id,name']);
        $user = Auth::user();
        $reach = $user instanceof User ? $tenant->accessibleLocationIdsFor($user, (int) $account->company_id) : [];

        return view('portal-admin.show', [
            'account' => $account,
            'events' => PortalEvent::query()->where('portal_user_id', $account->id)->with('staff:id,name')->orderByDesc('id')->limit(100)->get(),
            'labels' => PortalEvent::EVENTS,
            'canManage' => Gate::allows('manage', $account),
            'branchOptions' => $this->editing ? Location::query()->where('status', 'active')->when($reach !== null, fn ($q) => $q->whereIn('id', $reach))->orderBy('name')->pluck('name', 'id')->all() : [],
        ]);
    }
}
