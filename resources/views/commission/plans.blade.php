<div class="mx-auto max-w-4xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('commission.mine') }}" wire:navigate class="hover:text-brand-700">My commission</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">Commission schemes</h1>
        <p class="mt-1 text-sm text-slate-500">What each scheme pays, by salesperson, team and product group. A scheme’s rates are in versions: a published version never changes, so every commission run can be traced to the rates it used.</p>
    </div>

    <div class="card">
        <ul class="divide-y divide-slate-100">
            @forelse ($plans as $plan)
                <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3 text-sm" wire:key="cp-{{ $plan->id }}">
                    <span><a href="{{ route('commission.plans.show', $plan) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $plan->name }}</a> <span class="font-mono text-xs text-slate-500">{{ $plan->code }}</span>@if ($plan->status !== 'active') <span class="badge bg-slate-100 text-slate-500">Switched off</span>@endif</span>
                    <span class="text-xs text-slate-500">{{ isset($current[$plan->id]) ? 'Today: '.$current[$plan->id]->label() : 'No published version covers today' }}</span>
                </li>
            @empty
                <li class="px-5 py-6 text-center text-sm text-slate-500">No scheme yet.</li>
            @endforelse
        </ul>
        @if ($canEdit)
            <form wire:submit="createPlan" class="flex flex-wrap items-end gap-3 border-t border-slate-100 px-5 py-3" novalidate>
                <div><label for="cp-code" class="label">Code</label><input id="cp-code" type="text" wire:model="code" maxlength="20" class="input w-32 uppercase" placeholder="SALES">@error('code')<p class="error">{{ $message }}</p>@enderror</div>
                <div class="min-w-48 flex-1"><label for="cp-name" class="label">Name</label><input id="cp-name" type="text" wire:model="name" maxlength="150" class="input" placeholder="Sales commission 2026-27">@error('name')<p class="error">{{ $message }}</p>@enderror</div>
                <button type="submit" class="btn-primary">New scheme</button>
            </form>
        @endif
    </div>
</div>
