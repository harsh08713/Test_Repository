<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold text-slate-900">Customer portal</h1>
            <p class="mt-1 text-sm text-slate-500">The customers’ people who may sign in at <span class="font-mono">{{ url('/portal') }}</span> to see their own quotations, orders, invoices and tickets — never another customer’s, never an internal note.</p>
        </div>
        @if ($canInvite && ! $inviting)
            <button type="button" wire:click="startInvite" class="btn-primary">Invite someone</button>
        @endif
    </div>

    <x-status />

    @unless ($enabled)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">The portal is switched off for this company: nobody can sign in and no invitation can be sent. Switch it on in Settings → Customer portal.</div>
    @endunless

    @if ($inviting)
        <section class="card" aria-labelledby="pa-invite">
            <div class="card-header"><h2 id="pa-invite" class="text-sm font-semibold text-slate-900">Invite one of a customer’s people</h2></div>
            <form wire:submit="invite" class="card-body grid gap-4 sm:grid-cols-2" novalidate>
                <div class="sm:col-span-2">
                    <label for="pa-customer-search" class="label">Customer</label>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <input id="pa-customer-search" type="search" wire:model.live.debounce.400ms="customerSearch" class="input" placeholder="Find by name, code or GSTIN" aria-label="Find a customer">
                        <select id="pa-customer" wire:model="customerId" class="input" aria-label="Customer">
                            <option value="">Choose…</option>
                            @foreach ($customers as $c)
                                <option value="{{ $c->id }}" wire:key="pc-{{ $c->id }}">{{ $c->name }} ({{ $c->code }})</option>
                            @endforeach
                        </select>
                    </div>
                    @error('customer_ledger_id')<p class="error">{{ $message }}</p>@enderror
                    <p class="help">Approved, active customers only. They will see this customer’s records — choose carefully.</p>
                </div>
                <div>
                    <label for="pa-name" class="label">Person’s name</label>
                    <input id="pa-name" type="text" wire:model="name" maxlength="150" class="input" autocomplete="off">
                    @error('name')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="pa-email" class="label">Their own e-mail address</label>
                    <input id="pa-email" type="email" wire:model="email" maxlength="150" class="input" autocomplete="off">
                    @error('email')<p class="error">{{ $message }}</p>@enderror
                    <p class="help">The invitation goes there; it is also how they sign in.</p>
                </div>
                <div>
                    <label for="pa-mobile" class="label">Mobile (optional)</label>
                    <input id="pa-mobile" type="tel" wire:model="mobile" maxlength="20" class="input" autocomplete="off">
                    @error('mobile')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="pa-branch" class="label">Branch that serves them</label>
                    <select id="pa-branch" wire:model="locationId" class="input">
                        <option value="">Choose…</option>
                        @foreach ($branchOptions as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('location_id')<p class="error">{{ $message }}</p>@enderror
                    <p class="help">Tickets they raise go to this branch’s support desk.</p>
                </div>
                <div class="flex flex-wrap justify-end gap-2 sm:col-span-2">
                    <button type="button" wire:click="cancelInvite" class="btn-secondary">Cancel</button>
                    <button type="submit" class="btn-primary">Send the invitation</button>
                </div>
            </form>
        </section>
    @endif

    <div class="card">
        <div class="card-header">
            <div class="flex flex-wrap gap-3">
                <label for="pa-q" class="sr-only">Search</label>
                <input id="pa-q" type="search" wire:model.live.debounce.400ms="search" class="input w-64" placeholder="Name, e-mail or customer">
                <label for="pa-state" class="sr-only">State</label>
                <select id="pa-state" wire:model.live="stateFilter" class="input w-44">
                    <option value="">Every state</option>
                    @foreach ($states as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @if ($chosenName && ! $inviting)<span class="text-xs text-slate-500">Showing {{ $chosenName }} only · <a href="{{ route('portal-accounts.index') }}" wire:navigate class="text-brand-700 hover:underline">all customers</a></span>@endif
        </div>
        <div class="table-wrap">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500">
                    <tr><th class="px-4 py-2">Person</th><th class="px-4 py-2">Customer</th><th class="px-4 py-2">Branch</th><th class="px-4 py-2">State</th><th class="px-4 py-2">Last signed in</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($accounts as $a)
                        <tr wire:key="pa-{{ $a->id }}">
                            <td class="px-4 py-2"><a href="{{ route('portal-accounts.show', $a->id) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $a->name }}</a><span class="block text-xs text-slate-500">{{ $a->email }}</span></td>
                            <td class="px-4 py-2">{{ $a->customer?->name }}</td>
                            <td class="px-4 py-2">{{ $a->location?->name }}</td>
                            <td class="px-4 py-2"><span @class(['badge', 'bg-emerald-100 text-emerald-800' => $a->state === 'active', 'bg-sky-100 text-sky-800' => $a->state === 'invited', 'bg-slate-200 text-slate-700' => $a->state === 'revoked'])>{{ $states[$a->state] ?? $a->state }}</span></td>
                            <td class="px-4 py-2 text-slate-600">{{ $a->last_login_at ? \App\Modules\Shared\Support\Format::dateTime($a->last_login_at) : 'Never' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-6 text-center text-slate-500">No portal account{{ $search !== '' || $stateFilter !== '' ? ' matches' : ' yet' }}.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($accounts->hasPages())<div class="border-t border-slate-100 px-4 py-3">{{ $accounts->links() }}</div>@endif
    </div>
</div>
