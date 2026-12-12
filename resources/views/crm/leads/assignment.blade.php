@php
    use App\Modules\Shared\Support\Format;
@endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Lead assignment</h1>
            <p class="mt-1 text-sm text-slate-500">Who the new leads of a branch go to the moment they arrive — from IndiaMART, Just Dial, the website or typed in without an owner. A rule gives each lead in the branch’s pool to the next person on its list, in turn or to whoever has the fewest open leads, and skips people who are on leave. It acts as the person who saved it, so a hand-over is checked and recorded exactly as one made by hand, and the person is told.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" class="btn-primary" wire:click="newRule">New rule</button>
            <button type="button" class="btn-secondary" wire:click="runNow" wire:loading.attr="disabled" wire:target="runNow" data-testid="run-rules">Give out waiting leads now</button>
        </div>
    </div>

    @if ($notice !== '')<p class="rounded-md bg-emerald-50 px-4 py-2 text-sm text-emerald-800" aria-live="polite" data-testid="assignment-notice">{{ $notice }}</p>@endif

    @if ($editing)
        <form wire:submit="saveRule" class="card" data-testid="rule-form">
            <div class="card-header"><h2 class="text-sm font-semibold text-slate-900">{{ $ruleId === null ? 'New rule' : 'Change the rule' }}</h2></div>
            <div class="card-body grid gap-4 lg:grid-cols-2">
                <div>
                    <label for="ar-name" class="label">Name</label>
                    <input id="ar-name" type="text" wire:model="rule.name" class="input" maxlength="150" placeholder="Ahmedabad marketplace leads">
                    @error('rule.name')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="ar-branch" class="label">Branch</label>
                    <select id="ar-branch" wire:model.live="rule.location_id" class="input">
                        <option value="">Choose…</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @error('rule.location_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="ar-method" class="label">Share them out</label>
                    <select id="ar-method" wire:model="rule.method" class="input">@foreach ($methods as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                    @error('rule.method')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="ar-priority" class="label">Order <span class="font-normal text-slate-500">(the lowest is tried first)</span></label>
                    <input id="ar-priority" type="number" min="1" max="999" wire:model="rule.priority" class="input">
                    @error('rule.priority')<p class="error">{{ $message }}</p>@enderror
                </div>
                <fieldset>
                    <legend class="label">People <span class="font-normal text-slate-500">(turns go in the order they are ticked)</span></legend>
                    @if ($people === [])
                        <p class="text-sm text-slate-500">{{ ($rule['location_id'] ?? '') === '' ? 'Choose the branch first.' : 'Nobody you may hand leads to works in that branch.' }}</p>
                    @else
                        <div class="grid gap-1 sm:grid-cols-2">
                            @foreach ($people as $id => $name)
                                <label class="flex items-center gap-2 text-sm" wire:key="ar-p-{{ $id }}"><input type="checkbox" value="{{ $id }}" wire:model="rule.member_ids" class="size-4"> {{ $name }}</label>
                            @endforeach
                        </div>
                    @endif
                    @error('rule.member_ids')<p class="error">{{ $message }}</p>@enderror
                </fieldset>
                <fieldset>
                    <legend class="label">Only leads from <span class="font-normal text-slate-500">(none ticked = every source)</span></legend>
                    <div class="grid gap-1 sm:grid-cols-2">
                        @foreach ($sourceNames as $id => $name)
                            <label class="flex items-center gap-2 text-sm" wire:key="ar-s-{{ $id }}"><input type="checkbox" value="{{ $id }}" wire:model="rule.source_ids" class="size-4"> {{ $name }}</label>
                        @endforeach
                    </div>
                    @error('rule.source_ids')<p class="error">{{ $message }}</p>@enderror
                </fieldset>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="rule.skip_on_leave" class="size-4"> Skip people on approved leave today</label>
                <div>
                    <label for="ar-status" class="label">Status</label>
                    <select id="ar-status" wire:model="rule.status" class="input"><option value="active">On</option><option value="inactive">Off</option></select>
                </div>
                <div class="lg:col-span-2">
                    <label for="ar-remarks" class="label">Remarks</label>
                    <input id="ar-remarks" type="text" wire:model="rule.remarks" class="input" maxlength="1000">
                    @error('rule.remarks')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="flex flex-wrap gap-2 border-t border-slate-100 px-5 py-3">
                <button type="submit" class="btn-primary">Save the rule</button>
                <button type="button" class="btn-secondary" wire:click="cancelRule">Cancel</button>
                <p class="text-xs text-slate-500">A rule that is switched on gives out the leads that arrive from then on — never the pool already waiting.</p>
            </div>
        </form>
    @endif

    <div class="card">
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Order</th><th>Rule</th><th>Branch</th><th>To</th><th>Given out</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    @forelse ($rules as $r)
                        <tr wire:key="rule-{{ $r->id }}" data-rule="{{ $r->id }}">
                            <td class="tabular-nums">{{ $r->priority }}</td>
                            <td>
                                <span class="font-medium">{{ $r->name }}</span>
                                <span class="block text-xs text-slate-500">{{ $methods[$r->method] ?? $r->method }} · {{ empty($r->source_ids) ? 'every source' : implode(', ', array_filter(array_map(fn ($id) => $sourceNames[$id] ?? null, (array) $r->source_ids))) }} · acts as {{ $r->runAs?->name }}</span>
                                @if ($r->last_problem)<span class="block text-xs text-rose-700">{{ $r->last_problem }} ({{ Format::dateTime($r->last_problem_at) }})</span>@endif
                            </td>
                            <td>{{ $r->location?->name }}</td>
                            <td class="text-sm">{{ implode(', ', array_filter(array_map(fn ($id) => $staff[$id] ?? null, (array) $r->member_ids))) }}</td>
                            <td class="text-sm tabular-nums" data-given>{{ $r->assigned_count }}@if ($r->last_assigned_at)<span class="block text-xs text-slate-500">last to {{ $r->lastUser?->name }}, {{ Format::dateTime($r->last_assigned_at) }}</span>@endif</td>
                            <td><span class="badge {{ $r->isActive() ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600' }}">{{ $r->isActive() ? 'On' : 'Off' }}</span></td>
                            <td class="whitespace-nowrap text-right">
                                <button type="button" class="btn-ghost btn-sm" wire:click="editRule({{ $r->id }})">Change</button>
                                <button type="button" class="btn-ghost btn-sm" wire:click="switchRule({{ $r->id }})">{{ $r->isActive() ? 'Switch off' : 'Switch on' }}</button>
                                <button type="button" class="btn-ghost btn-sm text-rose-700" wire:click="removeRule({{ $r->id }})" wire:confirm="Remove this rule? Leads it gave out keep their owners.">Remove</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-500">No rules yet: new leads wait in the pool until somebody hands them out.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
