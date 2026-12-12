@php
    use App\Modules\Shared\Support\Format;
@endphp
<div class="mx-auto max-w-4xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('portal-accounts.index') }}" wire:navigate class="hover:text-brand-700">Customer portal</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $account->name }}</h1>
        <p class="mt-1 text-sm text-slate-600">{{ $account->email }} · for <a href="{{ route('crm.customers.show', $account->customer_ledger_id) }}" wire:navigate class="text-brand-700 hover:underline">{{ $account->customer?->name }}</a></p>
    </div>

    <x-status />
    @error('action')<div role="alert" class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800">{{ $message }}</div>@enderror

    <section class="card" aria-labelledby="pa-where">
        <div class="card-header">
            <h2 id="pa-where" class="text-sm font-semibold text-slate-900">Access</h2>
            <span @class(['badge', 'bg-emerald-100 text-emerald-800' => $account->state === 'active', 'bg-sky-100 text-sky-800' => $account->state === 'invited', 'bg-slate-200 text-slate-700' => $account->state === 'revoked'])>{{ \App\Modules\Portal\Models\PortalUser::STATES[$account->state] }}</span>
        </div>
        <dl class="grid gap-x-6 gap-y-3 px-5 py-4 text-sm sm:grid-cols-2">
            <div><dt class="text-xs text-slate-500">Mobile</dt><dd>{{ $account->mobile ?? '—' }}</dd></div>
            <div><dt class="text-xs text-slate-500">Branch that serves them</dt><dd>{{ $account->location?->name }}</dd></div>
            <div><dt class="text-xs text-slate-500">Invited</dt><dd>{{ $account->invited_at ? Format::dateTime($account->invited_at) : '—' }}{{ $account->inviter ? ' by '.$account->inviter->name : '' }}</dd></div>
            <div><dt class="text-xs text-slate-500">Accepted</dt><dd>{{ $account->activated_at ? Format::dateTime($account->activated_at) : 'Not yet' }}</dd></div>
            <div><dt class="text-xs text-slate-500">Last signed in</dt><dd>{{ $account->last_login_at ? Format::dateTime($account->last_login_at) : 'Never' }}</dd></div>
            @if ($account->state === 'invited')
                <div><dt class="text-xs text-slate-500">Invitation link works until</dt><dd>{{ $account->token_expires_at ? Format::dateTime($account->token_expires_at) : '—' }}{{ $account->token_expires_at?->isPast() ? ' (run out)' : '' }}</dd></div>
            @endif
            @if ($account->state === 'revoked')
                <div class="sm:col-span-2"><dt class="text-xs text-slate-500">Revoked</dt><dd>{{ Format::dateTime($account->revoked_at) }}{{ $account->revoker ? ' by '.$account->revoker->name : '' }} — {{ $account->revoke_reason }}</dd></div>
            @endif
        </dl>

        @if ($canManage)
            <div class="flex flex-wrap gap-2 border-t border-slate-100 px-5 py-3">
                @if ($account->state === 'invited')
                    <button type="button" wire:click="resendInvitation" class="btn-secondary btn-sm">Send the invitation again</button>
                @endif
                @if ($account->state !== 'revoked' && ! $editing)
                    <button type="button" wire:click="startEditing" class="btn-secondary btn-sm">Change details</button>
                @endif
                @if ($account->state !== 'revoked' && ! $revoking)
                    <button type="button" wire:click="startRevoking" class="btn-danger btn-sm">Revoke access</button>
                @endif
                @if ($account->state === 'revoked')
                    <button type="button" wire:click="reopenAccess" wire:confirm="Open access again? A new invitation is e-mailed and they choose a new password." class="btn-secondary btn-sm">Open access again</button>
                @endif
            </div>
        @endif

        @if ($editing)
            <form wire:submit="saveDetails" class="grid gap-4 border-t border-slate-100 px-5 py-4 sm:grid-cols-3" novalidate>
                <div><label for="pa-e-name" class="label">Name</label><input id="pa-e-name" type="text" wire:model="name" maxlength="150" class="input">@error('name')<p class="error">{{ $message }}</p>@enderror</div>
                <div><label for="pa-e-mobile" class="label">Mobile</label><input id="pa-e-mobile" type="tel" wire:model="mobile" maxlength="20" class="input">@error('mobile')<p class="error">{{ $message }}</p>@enderror</div>
                <div>
                    <label for="pa-e-branch" class="label">Branch</label>
                    <select id="pa-e-branch" wire:model="locationId" class="input">
                        @foreach ($branchOptions as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach
                    </select>
                    @error('location_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <p class="help sm:col-span-3">The e-mail address cannot be changed: it is what the person proved by accepting the invitation. For a new address, invite them again under it.</p>
                <div class="flex justify-end gap-2 sm:col-span-3"><button type="button" wire:click="cancelEditing" class="btn-secondary btn-sm">Cancel</button><button type="submit" class="btn-primary btn-sm">Save</button></div>
            </form>
        @endif

        @if ($revoking)
            <form wire:submit="revokeAccess" class="space-y-2 border-t border-slate-100 px-5 py-4" novalidate>
                <label for="pa-reason" class="label">Why is access being revoked?</label>
                <input id="pa-reason" type="text" wire:model="reason" maxlength="300" class="input" placeholder="Left the customer’s company">
                @error('reason')<p class="error">{{ $message }}</p>@enderror
                <div class="flex justify-end gap-2"><button type="button" wire:click="cancelRevoking" class="btn-secondary btn-sm">Keep access</button><button type="submit" class="btn-danger btn-sm">Revoke access</button></div>
            </form>
        @endif
    </section>

    <section class="card" aria-labelledby="pa-events">
        <div class="card-header"><h2 id="pa-events" class="text-sm font-semibold text-slate-900">What happened</h2><span class="text-xs text-slate-500">The newest first; kept for good</span></div>
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($events as $e)
                <li class="flex flex-wrap justify-between gap-2 px-5 py-2" wire:key="pe-{{ $e->id }}">
                    <span><span class="font-medium text-slate-800">{{ $labels[$e->event] ?? $e->event }}</span>{{ $e->detail ? ' — '.$e->detail : '' }}{{ $e->staff ? ' (by '.$e->staff->name.')' : '' }}</span>
                    <span class="text-xs text-slate-500">{{ Format::dateTime($e->created_at) }}{{ $e->ip ? ' · '.$e->ip : '' }}</span>
                </li>
            @empty
                <li class="px-5 py-4 text-slate-500">Nothing yet.</li>
            @endforelse
        </ul>
    </section>
</div>
