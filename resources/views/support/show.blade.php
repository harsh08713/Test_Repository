@php
    use App\Modules\Shared\Support\Format;

    $badges = ['open' => 'bg-sky-100 text-sky-800', 'in_progress' => 'bg-amber-100 text-amber-800', 'waiting_customer' => 'bg-violet-100 text-violet-800', 'resolved' => 'bg-emerald-100 text-emerald-800',
        'closed' => 'bg-slate-100 text-slate-600', 'cancelled' => 'bg-slate-100 text-slate-500'];
    $moveLabels = ['in_progress' => 'Start work', 'waiting_customer' => 'Wait for the customer', 'open' => 'Back to open'];
    $clockState = fn ($c) => match (true) {
        $c->state === 'running' && $c->paused_at !== null => 'paused',
        $c->state === 'running' && $c->breached_at !== null => 'missed — still running',
        $c->state === 'running' => 'running, due '.Format::dateTime($c->due_at),
        $c->state === 'met' => ($c->breached_at !== null ? 'met late' : 'met').' ('.Format::dateTime($c->stopped_at).')',
        default => 'stopped: '.$c->stop_reason,
    };
@endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('support.tickets.index') }}" wire:navigate class="hover:text-brand-700">Support tickets</a> › {{ $ticket->location?->name }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $ticket->subject }} <span class="font-mono text-base font-normal text-slate-500">{{ $ticket->ticket_number }}</span></h1>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                <span class="badge {{ $badges[$ticket->state] ?? '' }}">{{ $states[$ticket->state] }}</span>
                <span class="badge bg-slate-100 text-slate-700">{{ $priorities[$ticket->priority] }} priority</span>
                <span class="text-slate-600">{{ $ticket->category?->name }}</span>
                <span class="text-slate-600">· with {{ $ticket->owner?->name ?? 'nobody yet' }}</span>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canTake)<button type="button" wire:click="takeTicket" class="btn-primary">Take it</button>@endif
            @foreach ($moves as $to)<button type="button" wire:click="moveTicket('{{ $to }}')" class="btn-secondary">{{ $moveLabels[$to] ?? $states[$to] }}</button>@endforeach
            @if ($canWork)<button type="button" wire:click="openDialog('resolve')" class="btn-primary">Resolve…</button>@endif
            @if ($canClose)<button type="button" wire:click="openDialog('close')" class="btn-primary">Close</button>@endif
            @if ($canReopen)<button type="button" wire:click="openDialog('reopen')" class="btn-secondary">Open again…</button>@endif
            @if ($canAssign)<button type="button" wire:click="openDialog('assign')" class="btn-secondary">Give it to…</button>@endif
            @if ($canWork)<a href="{{ route('support.tickets.edit', $ticket) }}" wire:navigate class="btn-secondary">Edit</a>@endif
            @if ($canWork)<button type="button" wire:click="openDialog('cancel')" class="btn-ghost text-rose-700">Cancel…</button>@endif
        </div>
    </div>

    <x-status />
    @error('ticket')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @if ($ticket->state === 'resolved' || $ticket->state === 'closed')
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-900"><strong>Resolution:</strong> <span class="whitespace-pre-line">{{ $ticket->resolution }}</span></div>
    @endif
    @if ($ticket->state === 'cancelled')
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">Cancelled: {{ $ticket->cancel_reason }}</div>
    @endif

    <div class="grid gap-5 lg:grid-cols-3">
        <section class="card lg:col-span-2" aria-labelledby="tk-reported">
            <div class="card-header"><h2 id="tk-reported" class="text-sm font-semibold text-slate-900">What was reported</h2></div>
            <div class="card-body space-y-3 text-sm">
                <p class="whitespace-pre-line text-slate-800">{{ $ticket->description }}</p>
                <p class="text-xs text-slate-500">Raised {{ Format::dateTime($ticket->created_at) }} by {{ $ticket->creator?->name ?? 'a former user' }}@if ($ticket->first_responded_at) · first reply {{ Format::dateTime($ticket->first_responded_at) }}@endif</p>
            </div>
        </section>

        <section class="card" aria-labelledby="tk-customer">
            <div class="card-header"><h2 id="tk-customer" class="text-sm font-semibold text-slate-900">Customer</h2></div>
            <dl class="card-body space-y-2 text-sm">
                <div><dt class="text-xs text-slate-500">Customer</dt><dd class="text-slate-900">@if ($canViewCustomer)<a href="{{ route('crm.customers.show', $ticket->customer_ledger_id) }}" wire:navigate class="text-brand-700 hover:underline">{{ $ticket->party_name }}</a>@else{{ $ticket->party_name }}@endif</dd></div>
                @if ($ticket->contact_name || $ticket->contact_phone || $ticket->contact_email)
                    <div><dt class="text-xs text-slate-500">Contact</dt><dd class="text-slate-900">{{ implode(' · ', array_filter([$ticket->contact_name, $ticket->contact_phone, $ticket->contact_email])) }}</dd></div>
                @endif
                @if ($ticket->order)<div><dt class="text-xs text-slate-500">Sales order</dt><dd>@if ($canViewOrder)<a href="{{ route('sales.orders.show', $ticket->order) }}" wire:navigate class="font-mono text-brand-700 hover:underline">{{ $ticket->order->so_number }}</a>@else<span class="font-mono">{{ $ticket->order->so_number }}</span>@endif</dd></div>@endif
                @if ($ticket->invoice)<div><dt class="text-xs text-slate-500">Invoice</dt><dd>@if ($canViewInvoice)<a href="{{ route('sales.invoices.show', $ticket->invoice) }}" wire:navigate class="font-mono text-brand-700 hover:underline">{{ $ticket->invoice->invoice_number }}</a>@else<span class="font-mono">{{ $ticket->invoice->invoice_number }}</span>@endif</dd></div>@endif
                @if ($ticket->lead && $canViewLead)<div><dt class="text-xs text-slate-500">Enquiry</dt><dd><a href="{{ route('crm.leads.show', $ticket->lead) }}" wire:navigate class="font-mono text-brand-700 hover:underline">{{ $ticket->lead->lead_number }}</a></dd></div>@endif
            </dl>
        </section>
    </div>

    <section class="card" aria-labelledby="tk-talk">
        <div class="card-header"><h2 id="tk-talk" class="text-sm font-semibold text-slate-900">Conversation</h2><span class="text-xs text-slate-500">Replies are shown to the customer in the customer portal; internal notes never are. Nothing is e-mailed from here.</span></div>
        <div class="card-body space-y-4">
            <ul class="space-y-3">
                @forelse ($ticket->notes as $note)
                    <li wire:key="tn-{{ $note->id }}" @class(['rounded-lg px-3 py-2 text-sm', 'border border-emerald-200 bg-emerald-50' => $note->fromCustomer(), 'border border-sky-200 bg-sky-50' => ! $note->fromCustomer() && $note->visibility === 'customer', 'border border-amber-200 bg-amber-50' => $note->visibility === 'internal'])>
                        @if ($note->fromCustomer())
                            <p class="text-xs text-slate-600"><span class="font-medium text-slate-800">{{ $note->portalUser?->name ?? 'The customer' }}</span> · {{ Format::dateTime($note->created_at) }} · From the customer, through the portal</p>
                        @else
                            <p class="text-xs text-slate-600"><span class="font-medium text-slate-800">{{ $note->author?->name ?? 'A former user' }}</span> · {{ Format::dateTime($note->created_at) }} · {{ $visibilities[$note->visibility] }}</p>
                        @endif
                        <p class="mt-1 whitespace-pre-line break-words text-slate-900">{{ $note->body }}</p>
                    </li>
                @empty
                    <li class="text-sm text-slate-500">Nothing said yet.</li>
                @endforelse
            </ul>
            @if ($canNote)
                <form wire:submit="addNote" class="space-y-2" novalidate>
                    <div class="flex flex-wrap gap-4 text-sm">
                        @if ($canWork)<label class="flex items-center gap-2"><input type="radio" wire:model.live="noteVisibility" value="customer" class="size-4"> Reply to the customer</label>@endif
                        <label class="flex items-center gap-2"><input type="radio" wire:model.live="noteVisibility" value="internal" class="size-4"> Internal note</label>
                    </div>
                    <label for="tk-note" class="sr-only">{{ $noteVisibility === 'customer' ? 'Reply' : 'Note' }}</label>
                    <textarea id="tk-note" wire:model="noteBody" rows="3" class="input" maxlength="5000" placeholder="{{ $noteVisibility === 'customer' ? 'What the customer is told…' : 'For colleagues only…' }}"></textarea>
                    @error('noteBody')<p class="error">{{ $message }}</p>@enderror
                    @error('noteVisibility')<p class="error">{{ $message }}</p>@enderror
                    <div class="flex justify-end"><button type="submit" class="btn-primary btn-sm">{{ $noteVisibility === 'customer' ? 'Record the reply' : 'Add the note' }}</button></div>
                </form>
            @endif
        </div>
    </section>

    @if ($clocks->isNotEmpty())
        <section class="card" aria-labelledby="tk-sla">
            <div class="card-header"><h2 id="tk-sla" class="text-sm font-semibold text-slate-900">Service level</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($clocks as $c)
                    <li class="flex flex-wrap justify-between gap-2 px-5 py-2" wire:key="clk-{{ $c->id }}"><span class="text-slate-800">{{ $c->kind->short() }} · from {{ Format::dateTime($c->started_at) }}</span><span @class(['text-slate-600', 'font-medium text-rose-700' => $c->breached_at !== null])>{{ $clockState($c) }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    <livewire:documents.panel type="ticket" :id="$ticket->id" :key="'docs-'.$ticket->id" />

    <section class="card" aria-labelledby="tk-hist">
        <div class="card-header"><h2 id="tk-hist" class="text-sm font-semibold text-slate-900">History</h2></div>
        <ul class="divide-y divide-slate-100 text-sm">
            @foreach ($ticket->history as $h)
                <li class="px-5 py-2" wire:key="th-{{ $h->id }}">
                    <span class="text-slate-800">
                        @if ($h->event === 'state')
                            {{ $h->from_value ? ($states[$h->from_value] ?? $h->from_value).' → ' : 'Raised: ' }}<strong>{{ $states[$h->to_value] ?? $h->to_value }}</strong>
                        @else
                            Given to <strong>{{ $h->to_value ? ($people[(int) $h->to_value] ?? 'a former user') : 'nobody (the queue)' }}</strong>
                        @endif
                    </span>
                    <span class="block text-xs text-slate-500">{{ Format::dateTime($h->created_at) }} · {{ $h->byWhom() }}{{ $h->note ? ' · '.$h->note : '' }}</span>
                </li>
            @endforeach
        </ul>
    </section>

    @if ($dialog !== '')
        <div class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4" role="dialog" aria-modal="true" aria-labelledby="tk-dialog">
            <form wire:submit="confirmDialog" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="tk-dialog" class="text-sm font-semibold text-slate-900">{{ ['assign' => 'Give the ticket to', 'resolve' => 'Resolve the ticket', 'close' => 'Close the ticket', 'reopen' => 'Open the ticket again', 'cancel' => 'Cancel the ticket'][$dialog] }}</h2></div>
                <div class="card-body space-y-3 text-sm">
                    @if ($dialog === 'assign')
                        <div>
                            <label for="tk-owner" class="label">Who</label>
                            <select id="tk-owner" wire:model="ownerChoice" class="input"><option value="">Nobody (back to the queue)</option>@foreach ($owners as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                            @error('ownerChoice')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    @endif
                    <div>
                        <label for="tk-text" class="label">{{ ['assign' => 'Note (optional)', 'resolve' => 'How it was resolved', 'close' => 'Note (optional)', 'reopen' => 'Why it is not resolved', 'cancel' => 'Why it is cancelled'][$dialog] }}</label>
                        <textarea id="tk-text" wire:model="dialogText" rows="3" class="input" maxlength="5000"></textarea>
                        @error('dialogText')<p class="error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="flex justify-end gap-2 border-t border-slate-100 px-5 py-3">
                    <button type="button" wire:click="closeDialog" class="btn-ghost">Back</button>
                    <button type="submit" class="btn-primary">Confirm</button>
                </div>
            </form>
        </div>
    @endif
</div>
