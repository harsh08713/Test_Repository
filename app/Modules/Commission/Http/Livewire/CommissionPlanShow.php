<?php

namespace App\Modules\Commission\Http\Livewire;

use App\Models\User;
use App\Modules\Commission\Models\CommissionPlan;
use App\Modules\Commission\Models\CommissionPlanVersion;
use App\Modules\Commission\Services\CommissionPlanService;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\CRM\Models\SalesTeam;
use App\Modules\Masters\Models\ItemGroup;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One scheme: its versions, each version's rates, and — with `commission.edit` — the draft being prepared (dates, how returns count, the rates) and publishing it. A published version is shown
 * as it was published and never changes.
 */
#[Title('Commission scheme')]
class CommissionPlanShow extends Component
{
    #[Locked]
    public int $planId = 0;

    /** @var array<string, string> */
    public array $header = ['effective_from' => '', 'effective_to' => '', 'returns' => 'deduct', 'notes' => ''];

    /** @var list<array<string, string>> */
    public array $rules = [];

    public function mount(CommissionPlan $plan): void
    {
        abort_unless(Auth::user()?->can('commission.view') === true, 403);
        $this->planId = $plan->id;
        $this->loadDraft();
    }

    private function draftVersion(): ?CommissionPlanVersion
    {
        return CommissionPlanVersion::query()->where('commission_plan_id', $this->planId)->where('state', 'draft')->first();
    }

    private function loadDraft(): void
    {
        $draft = $this->draftVersion();

        if ($draft === null) {
            $this->rules = [];

            return;
        }

        $this->header = ['effective_from' => $draft->effective_from->toDateString(), 'effective_to' => $draft->effective_to?->toDateString() ?? '', 'returns' => $draft->returns, 'notes' => (string) $draft->notes];
        $this->rules = $draft->rules->map(fn ($r) => ['user_id' => (string) ($r->user_id ?? ''), 'sales_team_id' => (string) ($r->sales_team_id ?? ''), 'item_group_id' => (string) ($r->item_group_id ?? ''),
            'rate_percent' => rtrim(rtrim((string) $r->rate_percent, '0'), '.')])->values()->all();

        if ($this->rules === []) {
            $this->addRule();
        }
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    public function addRule(): void
    {
        $this->rules[] = ['user_id' => '', 'sales_team_id' => '', 'item_group_id' => '', 'rate_percent' => ''];
    }

    public function removeRule(int $index): void
    {
        unset($this->rules[$index]);
        $this->rules = array_values($this->rules);
    }

    public function newDraft(CommissionPlanService $service): void
    {
        if ($this->attempt(fn () => $service->draft(CommissionPlan::query()->findOrFail($this->planId), $this->user()), 'A new draft version was started from the latest one.')) {
            $this->loadDraft();
        }
    }

    public function saveDraft(CommissionPlanService $service): void
    {
        $draft = $this->draftVersion();
        abort_if($draft === null, 404);
        $this->attempt(fn () => $service->save($draft, $this->header + ['rules' => $this->rules], $this->user()), 'Draft saved.');
    }

    public function publishDraft(CommissionPlanService $service): void
    {
        $draft = $this->draftVersion();
        abort_if($draft === null, 404);

        // what is on the screen is saved first, so what is published is what the person sees
        if ($this->attempt(fn () => $service->save($draft, $this->header + ['rules' => $this->rules], $this->user()), '')
            && $this->attempt(fn () => $service->publish($draft->fresh(), $this->user()), 'Version '.$draft->version.' is published. It will not change; make a new version to change the rates.')) {
            $this->loadDraft();
        }
    }

    private function attempt(Closure $call, string $done): bool
    {
        $this->resetErrorBag();

        try {
            $call();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError(in_array($key, ['effective_from', 'effective_to', 'returns', 'notes'], true) ? 'header.'.$key : $key, $messages[0] ?? 'Check this.');
            }

            return false;
        } catch (FieldRuleException $e) {
            $this->addError('plan', $e->getMessage());

            return false;
        }

        $done === '' || session()->flash('status', $done);

        return true;
    }

    public function render(): View
    {
        $plan = CommissionPlan::query()->findOrFail($this->planId);
        $user = $this->user();

        return view('commission.plan', [
            'plan' => $plan,
            'versions' => CommissionPlanVersion::query()->where('commission_plan_id', $plan->id)->with(['rules.person:id,name', 'rules.team:id,name', 'rules.group:id,name', 'publisher:id,name'])
                ->orderByDesc('version')->get(),
            'canEdit' => $user->can('commission.edit'),
            'people' => $user->can('commission.edit') ? User::query()->whereIn('id', DB::table('company_user')->where('company_id', $plan->company_id)->select('user_id'))
                ->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all() : [],
            'teams' => SalesTeam::query()->orderBy('name')->pluck('name', 'id')->all(),
            'groups' => ItemGroup::query()->orderBy('name')->pluck('name', 'id')->all(),
            'returnsOptions' => CommissionPlanVersion::RETURNS,
        ]);
    }
}
