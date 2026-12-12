<?php

namespace App\Modules\CRM\Http\Livewire\Leads;

use App\Models\User;
use App\Modules\CRM\Models\LeadAssignmentRule;
use App\Modules\CRM\Models\LeadSource;
use App\Modules\CRM\Services\LeadAssigner;
use App\Modules\CRM\Services\SalesTeamService;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Lead assignment rules: who the new leads of a branch go to, in turn or to whoever has the fewest open leads. For whoever hands leads out (`lead.assign`);
 * every rule is saved, switched and applied only through LeadAssigner.
 */
#[Title('Lead assignment')]
class LeadAssignmentRules extends Component
{
    public bool $editing = false;

    #[Locked]
    public ?int $ruleId = null;

    /** @var array<string, mixed> */
    public array $rule = [];

    #[Locked]
    public string $notice = '';

    public function mount(): void
    {
        $this->actor();
    }

    public function newRule(): void
    {
        $branches = Location::query()->where('status', 'active')->pluck('id');

        $this->resetErrorBag();
        $this->ruleId = null;
        $this->rule = ['name' => '', 'location_id' => $branches->count() === 1 ? (string) $branches->first() : '', 'method' => 'round_robin', 'member_ids' => [],
            'source_ids' => [], 'priority' => '100', 'skip_on_leave' => true, 'status' => 'active', 'remarks' => ''];
        $this->editing = true;
    }

    public function editRule(int $id): void
    {
        $rule = LeadAssignmentRule::query()->findOrFail($id);
        $this->resetErrorBag();
        $this->ruleId = (int) $rule->getKey();
        $this->rule = [
            'name' => $rule->name, 'location_id' => (string) $rule->location_id, 'method' => $rule->method,
            'member_ids' => array_map('strval', (array) $rule->member_ids), 'source_ids' => array_map('strval', (array) ($rule->source_ids ?? [])),
            'priority' => (string) $rule->priority, 'skip_on_leave' => $rule->skip_on_leave, 'status' => $rule->status, 'remarks' => (string) $rule->remarks,
        ];
        $this->editing = true;
    }

    public function cancelRule(): void
    {
        $this->editing = false;
        $this->resetErrorBag();
    }

    public function saveRule(LeadAssigner $assigner): void
    {
        $this->resetErrorBag();
        $rule = $this->ruleId === null ? null : LeadAssignmentRule::query()->findOrFail($this->ruleId);
        $saved = $assigner->save($rule, $this->rule, $this->actor());

        $this->editing = false;
        $this->notice = "Saved “{$saved->name}”. ".($saved->isActive() ? 'New leads in its branch’s pool are given out from now on.' : 'It is switched off.');
    }

    public function switchRule(int $id, LeadAssigner $assigner): void
    {
        $rule = LeadAssignmentRule::query()->findOrFail($id);
        $input = [
            'name' => $rule->name, 'location_id' => (string) $rule->location_id, 'method' => $rule->method, 'member_ids' => (array) $rule->member_ids,
            'source_ids' => (array) ($rule->source_ids ?? []), 'priority' => (string) $rule->priority, 'skip_on_leave' => $rule->skip_on_leave,
            'status' => $rule->isActive() ? 'inactive' : 'active', 'remarks' => (string) $rule->remarks,
        ];

        try {
            $saved = $assigner->save($rule, $input, $this->actor());
        } catch (ValidationException $e) {
            $this->notice = 'Not switched: '.implode(' ', $e->validator->errors()->all());

            return;
        }

        $this->notice = "“{$saved->name}” is ".($saved->isActive() ? 'on: it gives out the leads that arrive from now.' : 'off.');
    }

    public function removeRule(int $id, LeadAssigner $assigner): void
    {
        $rule = LeadAssignmentRule::query()->findOrFail($id);
        $assigner->delete($rule, $this->actor());
        $this->notice = "Removed “{$rule->name}”. Leads it gave out keep their owners.";
    }

    /** Apply the rules on this page now, instead of waiting for the next minute. */
    public function runNow(LeadAssigner $assigner): void
    {
        $this->actor();
        $given = $assigner->runRules(LeadAssignmentRule::query()->where('status', 'active')->orderBy('priority')->orderBy('id')->get());
        $this->notice = $given === 0 ? 'No lead was waiting for these rules.' : "{$given} ".($given === 1 ? 'lead was' : 'leads were').' given out.';
    }

    public function render(SalesTeamService $teams): View
    {
        $actor = $this->actor();
        $rules = LeadAssignmentRule::query()->with(['location:id,name', 'lastUser:id,name', 'runAs:id,name'])->orderBy('priority')->orderBy('id')->get();
        $staff = $teams->staff();
        $sources = LeadSource::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all();

        $chosenBranch = $this->editing && ctype_digit((string) ($this->rule['location_id'] ?? '')) ? (int) $this->rule['location_id'] : null;
        $people = $chosenBranch === null ? [] : array_intersect_key($teams->assignees($actor), $teams->staffInBranch($chosenBranch));

        return view('crm.leads.assignment', [
            'rules' => $rules,
            'staff' => $staff,
            'sourceNames' => $sources,
            'branches' => Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'people' => $people,
            'methods' => LeadAssigner::METHODS,
        ]);
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->can('lead.assign'), 403);

        return $user;
    }
}
