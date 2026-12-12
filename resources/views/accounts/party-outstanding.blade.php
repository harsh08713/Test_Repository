@php use App\Modules\Shared\Support\Format; @endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="max-w-3xl">
            <a href="{{ route('accounts.outstanding.index', ['side' => $receivable ? 'receivable' : 'payable']) }}" wire:navigate class="text-sm text-brand-700 hover:underline">← Outstanding</a>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $ledger->name }}</h1>
            <p class="mt-1 text-sm text-slate-500">{{ $ledger->code }} · {{ $receivable ? 'Customer: what they owe us' : 'Supplier: what we owe them' }} · credit {{ $ledger->credit_days !== null ? $ledger->credit_days.' days' : 'days not set' }}. As on {{ now()->format('d-m-Y') }}, at your branches.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canEdit && bccomp($position['on_account'], '0', 2) > 0 && $openRows !== [])
                <button type="button" wire:click="settleOldest" wire:confirm="Set all of {{ $ledger->name }}’s money on account against the oldest open bills?" class="btn-secondary">Set money on account against the oldest bills</button>
            @endif
            @if ($canRemind && $openRows !== [])
                <a href="{{ route('accounts.outstanding.letter', $ledger->id) }}" class="btn-secondary">Statement (PDF)</a>
                <button type="button" wire:click="startLetter" class="btn-primary">E-mail the statement</button>
            @endif
        </div>
    </div>

    <x-status />
    @if ($notice !== '')<p class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{{ $notice }}</p>@endif
    @error('settle')<p class="error" role="alert">{{ $message }}</p>@enderror

    <div class="grid gap-3 sm:grid-cols-4">
        <div class="card p-4"><p class="text-xs text-slate-500">Outstanding</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">₹ {{ Format::number($position['outstanding'], 2) }}</p></div>
        <div class="card p-4"><p class="text-xs text-slate-500">Of which overdue</p><p class="mt-1 text-xl font-semibold tabular-nums {{ bccomp($position['overdue'], '0', 2) > 0 ? 'text-rose-700' : 'text-slate-900' }}">₹ {{ Format::number($position['overdue'], 2) }}</p></div>
        <div class="card p-4"><p class="text-xs text-slate-500">On account</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">₹ {{ Format::number($position['on_account'], 2) }}</p></div>
        <div class="card p-4"><p class="text-xs text-slate-500">Net</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">₹ {{ Format::number($position['net'], 2) }}</p></div>
    </div>

    @if ($writingLetter)
        <form wire:submit="sendLetter" class="card" novalidate>
            <div class="card-header"><h2 class="text-sm font-semibold text-slate-900">E-mail the statement to {{ $ledger->name }}</h2></div>
            <div class="card-body space-y-3">
                <p class="text-sm text-slate-600">It goes to {{ $ledger->email ?: 'the e-mail address on the ledger (there is none yet)' }}, with every open bill and money on account as a PDF, from the company’s name. Replies come to you.</p>
                <div>
                    <label for="pl-note" class="label">A note of your own (optional)</label>
                    <textarea id="pl-note" rows="3" wire:model="letterNote" class="input" maxlength="1000"></textarea>
                    @error('letterNote')<p class="error">{{ $message }}</p>@enderror
                </div>
                @error('letter')<p class="error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                <button type="button" wire:click="dropLetter" class="btn-secondary">Back</button>
                <button type="submit" class="btn-primary">Send</button>
            </div>
        </form>
    @endif

    <section class="card" aria-labelledby="po-bills">
        <div class="card-header"><h2 id="po-bills" class="text-sm font-semibold text-slate-900">Open bills</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Bill</th><th>Dated</th><th>Due</th><th>Branch</th><th class="text-right">Amount (₹)</th><th class="text-right">Settled (₹)</th><th class="text-right">Due now (₹)</th><th class="text-right">Days overdue</th></tr></thead>
                <tbody>
                    @forelse ($openRows as $b)
                        <tr wire:key="pb-{{ $b['id'] }}">
                            <td>
                                @if ($b['invoice_id'] !== null && $seesInvoices)
                                    <a href="{{ route('sales.invoices.show', $b['invoice_id']) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $b['number'] }}</a>
                                @else
                                    <span class="font-mono text-xs">{{ $b['number'] }}</span>
                                @endif
                                <span class="block text-xs text-slate-500">{{ $b['origin'] }}</span>
                            </td>
                            <td class="tabular-nums">{{ Format::date($b['date']) }}</td>
                            <td class="tabular-nums">{{ Format::date($b['due']) }}</td>
                            <td>{{ $branchNames[$b['location_id']] ?? '' }}</td>
                            <td class="text-right tabular-nums">{{ Format::number($b['amount'], 2) }}</td>
                            <td class="text-right tabular-nums">{{ bccomp($b['settled'], '0', 2) !== 0 ? Format::number($b['settled'], 2) : '' }}</td>
                            <td class="text-right font-semibold tabular-nums">{{ Format::number($b['outstanding'], 2) }}</td>
                            <td class="text-right tabular-nums {{ $b['days_overdue'] > 0 ? 'text-rose-700' : 'text-slate-500' }}">{{ $b['days_overdue'] > 0 ? $b['days_overdue'] : 'not due' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="py-8 text-center text-slate-500">No open bills at your branches.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="card" aria-labelledby="po-money">
        <div class="card-header"><h2 id="po-money" class="text-sm font-semibold text-slate-900">Money on account</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>From</th><th>Dated</th><th class="text-right">Amount (₹)</th><th class="text-right">Set against bills (₹)</th><th class="text-right">On account (₹)</th><th><span class="sr-only">Action</span></th></tr></thead>
                <tbody>
                    @forelse ($position['money'] as $m)
                        <tr wire:key="pm-{{ $m->source }}-{{ $m->source_id }}">
                            <td>
                                @if ($m->source === 'return')
                                    <span class="font-mono text-xs">{{ $m->number }}</span> <span class="block text-xs text-slate-500">Credit note</span>
                                @else
                                    <a href="{{ route('accounts.vouchers.show', $m->voucher_id) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $m->number }}</a>
                                    <span class="block text-xs text-slate-500">{{ \App\Modules\Accounting\Enums\VoucherType::tryFrom((string) $m->what)?->label() }}</span>
                                @endif
                            </td>
                            <td class="tabular-nums">{{ Format::date((string) $m->on_date) }}</td>
                            <td class="text-right tabular-nums">{{ Format::number($m->amount, 2) }}</td>
                            <td class="text-right tabular-nums">{{ bccomp((string) $m->used, '0', 2) !== 0 ? Format::number($m->used, 2) : '' }}</td>
                            <td class="text-right font-semibold tabular-nums">{{ Format::number($m->unallocated, 2) }}</td>
                            <td class="text-right">
                                @if ($canEdit && $openRows !== [])
                                    <button type="button" wire:click="startSettle('{{ $m->source }}', {{ $m->source_id }})" class="btn-ghost btn-sm">Set against bills</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-8 text-center text-slate-500">No money on account.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($settling)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="ps-title">
            <form wire:submit="saveSettle" class="card w-full max-w-3xl" novalidate>
                <div class="card-header"><h2 id="ps-title" class="text-sm font-semibold text-slate-900">Set {{ $settling->number }} against bills</h2></div>
                <div class="card-body space-y-3">
                    <p class="text-sm text-slate-600">₹ {{ Format::number($settling->unallocated, 2) }} of it is on account. Enter how much goes against each bill; what is left stays on account. The books do not change.</p>
                    <div class="flex justify-end"><button type="button" wire:click="fillSettle" class="btn-secondary btn-sm">Fill oldest first</button></div>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead><tr><th>Bill</th><th>Due</th><th class="text-right">Can take (₹)</th><th class="text-right">Set (₹)</th></tr></thead>
                            <tbody>
                                @foreach ($openRows as $b)
                                    <tr wire:key="ps-{{ $b['id'] }}">
                                        <td class="font-mono text-xs">{{ $b['number'] }}</td>
                                        <td class="tabular-nums {{ $b['days_overdue'] > 0 ? 'text-rose-700' : '' }}">{{ Format::date($b['due']) }}</td>
                                        <td class="text-right tabular-nums">{{ Format::number($b['available'], 2) }}</td>
                                        <td class="text-right">
                                            <label for="ps-{{ $b['id'] }}" class="sr-only">Against {{ $b['number'] }}</label>
                                            <input id="ps-{{ $b['id'] }}" type="text" inputmode="decimal" wire:model="amounts.{{ $b['id'] }}" class="input w-32 text-right tabular-nums" autocomplete="off">
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @error('amounts')<p class="error" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dropSettle" class="btn-secondary">Back</button>
                    <button type="submit" class="btn-primary">Set against the bills</button>
                </div>
            </form>
        </div>
    @endif

    <section class="card" aria-labelledby="po-hist">
        <div class="card-header"><h2 id="po-hist" class="text-sm font-semibold text-slate-900">What was set against the bills</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>On</th><th>Bill</th><th>From</th><th>How</th><th class="text-right">Amount (₹)</th><th>By</th><th><span class="sr-only">Action</span></th></tr></thead>
                <tbody>
                    @forelse ($history as $h)
                        <tr wire:key="ph-{{ $h['id'] }}">
                            <td class="tabular-nums">{{ Format::date($h['on']) }}</td>
                            <td class="font-mono text-xs">{{ $h['bill'] }}</td>
                            <td>
                                @if ($h['voucher_id'])
                                    <a href="{{ route('accounts.vouchers.show', $h['voucher_id']) }}" wire:navigate class="font-mono text-xs text-brand-700 hover:underline">{{ $h['voucher_number'] }}</a>
                                @elseif ($h['return_id'])
                                    <span class="font-mono text-xs">{{ $h['return_number'] }}</span>
                                @endif
                            </td>
                            <td>
                                {{ \App\Modules\Accounting\Models\BillAllocation::labelFor($h['kind']) }}
                                @if ($h['undone']) <span class="badge bg-slate-200 text-slate-700">undone</span> @endif
                                @if ($h['reason']) <span class="block text-xs text-slate-500">{{ $h['reason'] }}</span> @endif
                            </td>
                            <td class="text-right tabular-nums {{ bccomp($h['amount'], '0', 2) < 0 ? 'text-slate-500' : '' }}">{{ Format::number($h['amount'], 2) }}</td>
                            <td>{{ $h['by'] ?? 'System' }}</td>
                            <td class="text-right">
                                @if ($canEdit && $h['undoable'])
                                    <button type="button" wire:click="askUndo({{ $h['id'] }})" class="btn-ghost btn-sm text-rose-600">Undo</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-8 text-center text-slate-500">Nothing set against these bills yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($undoing !== 0)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="pu-title">
            <form wire:submit="saveUndo" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="pu-title" class="text-sm font-semibold text-slate-900">Undo a settlement</h2></div>
                <div class="card-body space-y-4">
                    <p class="text-sm text-slate-600">The bill is due again and the money goes back on account. The books do not change, and the settlement stays in the history with your reason.</p>
                    <div>
                        <label for="pu-reason" class="label">Why?</label>
                        <textarea id="pu-reason" rows="3" wire:model="undoReason" class="input" maxlength="500"></textarea>
                        @error('reason')<p class="error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dropUndo" class="btn-secondary">Back</button>
                    <button type="submit" class="btn-primary">Undo it</button>
                </div>
            </form>
        </div>
    @endif

    @if ($receivable && $letters->isNotEmpty())
        <section class="card" aria-labelledby="po-letters">
            <div class="card-header"><h2 id="po-letters" class="text-sm font-semibold text-slate-900">Statements sent</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($letters as $l)
                    <li class="flex flex-wrap justify-between gap-3 px-5 py-2" wire:key="pl-{{ $l->id }}">
                        <span>{{ $l->channel === 'email' ? 'E-mailed to '.$l->sent_to : 'Downloaded' }} · ₹ {{ Format::number($l->outstanding, 2) }} outstanding, ₹ {{ Format::number($l->overdue, 2) }} overdue · {{ $l->maker?->name }}</span>
                        <span class="tabular-nums text-xs text-slate-500">{{ $l->created_at?->format('d-m-Y H:i') }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
