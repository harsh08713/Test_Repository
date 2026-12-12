@php use App\Modules\Shared\Support\Format; @endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('accounts.vouchers.index') }}" wire:navigate class="hover:text-brand-700">Vouchers</a> › {{ $voucher->location?->name }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $voucher->voucher_type->label() }} <span class="font-mono">{{ $voucher->voucher_number }}</span></h1>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                @if ($voucher->isCancelled() || $voucher->reversed_at || $voucher->isPosted())
                    <span class="badge {{ $voucher->isPosted() && ! $voucher->reversed_at ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700' }}">{{ $voucher->stateLabel() }}</span>
                @else
                    <span class="badge {{ $voucher->approval_status->badge() }}">{{ $voucher->approval_status->label() }}</span>
                @endif
                <span class="tabular-nums text-slate-600">Dated {{ $voucher->voucher_date->format('d-m-Y') }} · year {{ $voucher->financialYear?->label }} · {{ $voucher->isAutomatic() ? 'made automatically' : 'entered by '.$voucher->maker?->name }}</span>
            </div>
            @if ($voucher->narration)<p class="mt-2 max-w-2xl text-sm text-slate-700">{{ $voucher->narration }}</p>@endif
            @if ($voucher->reference_no)<p class="mt-1 text-sm text-slate-500">Reference {{ $voucher->reference_no }}{{ $voucher->reference_date ? ' of '.$voucher->reference_date->format('d-m-Y') : '' }}</p>@endif
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canEdit) <a href="{{ route('accounts.vouchers.edit', $voucher) }}" wire:navigate class="btn-secondary">Edit</a> @endif
            @if ($canPost) <button type="button" wire:click="postNow" class="btn-primary">Post now</button> @endif
            @if ($canReverse && ! $pendingReversal) <button type="button" wire:click="ask('reverse')" class="btn-secondary">Reverse…</button> @endif
            @if ($canCancel) <button type="button" wire:click="ask('cancel')" class="btn-ghost text-rose-600">Cancel it…</button> @endif
        </div>
    </div>

    <x-status />
    @if ($notice)<div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{{ $notice }}</div>@endif
    @error('workflow')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @if ($source)
        <div class="rounded-lg border border-brand-100 bg-brand-50 px-3 py-2 text-sm text-slate-700">Made automatically from {{ $source['what'] }}
            @if ($source['url'])<a href="{{ $source['url'] }}" wire:navigate class="font-mono text-brand-700 hover:underline">{{ $source['number'] }}</a>@else<span class="font-mono">{{ $source['number'] }}</span>@endif,
            which was approved; its accounts come from Automatic posting. It is not changed or reversed by hand{{ $voucher->voucher_type->value === 'sales' && $voucher->source_event === 'post' ? ': cancelling the invoice reverses it' : '' }}.</div>
    @endif
    @if ($voucher->isApproved() && ! $voucher->isPosted() && $voucher->post_error)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">Approved but not in the books yet: {{ $voucher->post_error }} It is tried again every 15 minutes{{ $canPost ? ', or press Post now once the cause is put right' : '' }}.</div>
    @endif
    @if ($voucher->isCancelled())
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">Cancelled on {{ $voucher->cancelled_at->format('d-m-Y') }}: {{ $voucher->cancel_reason }}</div>
    @endif
    @if ($voucher->reverses)
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">This reverses <a href="{{ route('accounts.vouchers.show', $voucher->reverses_voucher_id) }}" wire:navigate class="font-mono text-brand-700 hover:underline">{{ $voucher->reverses->voucher_number }}</a>: every line is on the other side.</div>
    @endif
    @if ($voucher->reversedBy)
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">Reversed on {{ $voucher->reversed_at->format('d-m-Y') }} by <a href="{{ route('accounts.vouchers.show', $voucher->reversed_by_voucher_id) }}" wire:navigate class="font-mono text-brand-700 hover:underline">{{ $voucher->reversedBy->voucher_number }}</a>.</div>
    @elseif ($pendingReversal)
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">A reversal is on its way: <a href="{{ route('accounts.vouchers.show', $pendingReversal->id) }}" wire:navigate class="font-mono text-brand-700 hover:underline">{{ $pendingReversal->voucher_number }}</a>.</div>
    @endif

    <section class="card" aria-labelledby="s-lines">
        <div class="card-header"><h2 id="s-lines" class="text-sm font-semibold text-slate-900">Entries</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>#</th><th>Account</th><th>Cost centre</th><th>Note</th><th class="text-right">Debit (₹)</th><th class="text-right">Credit (₹)</th></tr></thead>
                <tbody>
                    @foreach ($voucher->lines as $line)
                        <tr wire:key="vl-{{ $line->id }}">
                            <td class="tabular-nums text-slate-500">{{ $line->line_no }}</td>
                            <td class="font-medium text-slate-900">{{ $line->ledger?->name }} <span class="block text-xs font-normal text-slate-500">{{ $line->ledger?->code }}</span></td>
                            <td>{{ $line->costCenter?->name ?? '—' }}</td>
                            <td class="max-w-xs text-slate-600">
                                {{ $line->narration ?? '' }}
                                @php
                                    $lineBills = $madeBills->get($line->id, collect());
                                    $lineAllocs = $madeAllocations->get($line->id, collect());
                                @endphp
                                @if ($lineBills->isNotEmpty() || $lineAllocs->isNotEmpty())
                                    <ul class="mt-1 space-y-0.5 text-xs text-slate-600">
                                        @foreach ($lineBills as $b)
                                            <li>New bill <span class="font-mono">{{ $b->bill_number }}</span>, due {{ $b->due_date->format('d-m-Y') }}{{ $b->isCancelled() ? ' (cancelled)' : '' }}</li>
                                        @endforeach
                                        @foreach ($lineAllocs as $a)
                                            <li>{{ bccomp((string) $a->amount, '0', 2) < 0 ? 'Undone' : 'Against' }} <span class="font-mono">{{ $a->bill_number }}</span>: ₹ {{ Format::number(ltrim((string) $a->amount, '-'), 2) }}</li>
                                        @endforeach
                                    </ul>
                                @elseif ($line->bill_mode === 'source')
                                    <p class="mt-1 text-xs text-slate-600">The return sets itself against its invoice’s bill.</p>
                                @elseif ($voucher->posted_at === null && $line->bill_mode !== null)
                                    <p class="mt-1 text-xs text-slate-600">
                                        @if ($line->bill_mode === 'new')
                                            A new bill{{ $line->bill_reference ? ' numbered '.$line->bill_reference : '' }}, when posted.
                                        @elseif ($line->bill_mode === 'oldest')
                                            Against the oldest open bills, when posted.
                                        @elseif ($line->bill_mode === 'on_account')
                                            On account.
                                        @elseif ($line->bill_mode === 'named')
                                            Against
                                            @foreach ($line->namedBills as $nb)
                                                <span class="font-mono">{{ $nb->bill?->bill_number }}</span> ₹ {{ Format::number($nb->amount, 2) }}{{ $loop->last ? '' : ',' }}
                                            @endforeach
                                        @endif
                                    </p>
                                @endif
                            </td>
                            <td class="text-right tabular-nums">{{ bccomp((string) $line->debit, '0', 2) > 0 ? Format::number($line->debit, 2) : '' }}</td>
                            <td class="text-right tabular-nums">{{ bccomp((string) $line->credit, '0', 2) > 0 ? Format::number($line->credit, 2) : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr class="font-semibold"><td colspan="4" class="text-right">Total</td><td class="text-right tabular-nums">{{ Format::number($debit, 2) }}</td><td class="text-right tabular-nums">{{ Format::number($credit, 2) }}</td></tr>
                </tfoot>
            </table>
        </div>
    </section>

    @if ($voucher->posted_at !== null && $seesOutstanding && ($madeBills->isNotEmpty() || $madeAllocations->isNotEmpty()))
        <p class="text-sm text-slate-600">What this voucher did to bills is on each party’s page under <a href="{{ route('accounts.outstanding.index') }}" wire:navigate class="text-brand-700 hover:underline">Outstanding</a>.</p>
    @endif

    @unless ($voucher->isCancelled() || $voucher->isAutomatic())
        <livewire:shared.approval-panel type="voucher" :id="$voucher->id" :key="'ap-'.$voucher->id" />
    @endunless

    @if ($history->isNotEmpty())
        <section class="card" aria-labelledby="s-hist">
            <div class="card-header"><h2 id="s-hist" class="text-sm font-semibold text-slate-900">Audit trail</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($history as $entry)
                    <li class="flex justify-between gap-3 px-5 py-2" wire:key="h-{{ $entry->id }}"><span>{{ str_replace('_', ' ', ucfirst((string) ($entry->event ?? $entry->description))) }} · {{ $entry->causer?->name ?? 'System' }}</span><span class="tabular-nums text-xs text-slate-500">{{ $entry->created_at?->format('d-m-Y H:i') }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($asking !== '')
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="a-title">
            <form wire:submit="confirmAsked" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="a-title" class="text-sm font-semibold text-slate-900">{{ $asking === 'reverse' ? 'Reverse' : 'Cancel' }} voucher {{ $voucher->voucher_number }}</h2></div>
                <div class="card-body space-y-4">
                    @if ($asking === 'reverse')
                        <p class="text-sm text-slate-600">A new {{ strtolower($voucher->voucher_type->label()) }} voucher is made with every line on the other side. It goes for approval like any other; this voucher is marked reversed when it is posted.</p>
                        <div>
                            <label for="a-date" class="label">Date of the reversal</label>
                            <input id="a-date" type="date" wire:model="reverseOn" min="{{ $voucher->voucher_date->toDateString() }}" max="{{ now()->toDateString() }}" class="input">
                            @error('date')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    @endif
                    <div>
                        <label for="a-reason" class="label">Why?</label>
                        <textarea id="a-reason" rows="3" wire:model="reason" class="input" maxlength="500"></textarea>
                        @error('reason')<p class="error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Back</button>
                    <button type="submit" class="btn-primary">{{ $asking === 'reverse' ? 'Make the reversal' : 'Cancel the voucher' }}</button>
                </div>
            </form>
        </div>
    @endif
</div>
