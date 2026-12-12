@php
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $money = fn ($v) => '₹ '.number_format((float) $v, 2);
    $date = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d-m-Y') : '—';
    $badges = ['draft' => 'bg-slate-100 text-slate-700', 'sent' => 'bg-amber-100 text-amber-800', 'completed' => 'bg-emerald-100 text-emerald-800', 'cancelled' => 'bg-slate-100 text-slate-500'];
    $movementLabels = ['sent' => 'sent', 'returned' => 'returned unused', 'wasted' => 'lost / written off'];
@endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('job-work.index') }}" wire:navigate class="hover:text-brand-700">Job work</a></p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $order->order_number }}</h1>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm text-slate-600">
                <span class="badge {{ $badges[$order->state] ?? '' }}">{{ $states[$order->state] ?? $order->state }}</span>
                <span>{{ $order->process }} by <strong class="text-slate-900">{{ $order->supplier_name }}</strong></span>
                <span>· {{ $order->location?->name }}</span>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canEdit)<a href="{{ route('job-work.edit', $order) }}" wire:navigate class="btn-secondary">Edit</a>@endif
            @if ($canMove && $order->state === 'sent')<button type="button" wire:click="openDialog('complete')" class="btn-secondary">Complete</button>@endif
            @if ($canCancel && $entries->isEmpty())<button type="button" wire:click="openDialog('cancel')" class="btn-ghost">Cancel the order</button>@endif
        </div>
    </div>

    <x-status />
    @error('workflow')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror
    @if ($f['overdue'])<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800" role="alert">Material has been with the job worker past {{ $date($f['due_back_by']) }}. Under GST, inputs sent for job work and not brought back within a year are treated as supplied to the job worker: bring them back, or account for them.</div>@endif

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="card card-body"><p class="text-xs text-slate-500">Comes back as</p><p class="mt-1 font-semibold text-slate-900">{{ $order->output_item_name }}</p><p class="text-xs text-slate-500">{{ $qty($f['expected']) }} {{ $order->outputItem?->baseUnit?->code }} expected · {{ $money($order->rate) }} a unit</p></div>
        <div class="card card-body"><p class="text-xs text-slate-500">Received</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">{{ $qty($f['good']) }}</p><p class="text-xs text-slate-500">{{ $qty($f['rejected']) }} rejected · {{ $qty($f['still_expected']) }} still expected</p></div>
        <div class="card card-body"><p class="text-xs text-slate-500">With the job worker</p><p class="mt-1 text-xl font-semibold tabular-nums {{ bccomp($f['with_worker_value'], '0', 2) > 0 ? 'text-amber-700' : 'text-slate-900' }}">{{ $money($f['with_worker_value']) }}</p><p class="text-xs text-slate-500">at its sending cost</p></div>
        <div class="card card-body"><p class="text-xs text-slate-500">Sent first on · due back by</p><p class="mt-1 font-semibold tabular-nums text-slate-900">{{ $date($f['first_sent_at']) }} · {{ $date($f['due_back_by']) }}</p><p class="text-xs text-slate-500">Job charges so far {{ $money($f['charges']) }}</p></div>
    </div>

    <section class="card" aria-labelledby="jw-material">
        <div class="card-header"><h2 id="jw-material" class="text-sm font-semibold text-slate-900">Material</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Item</th><th class="text-right">Planned</th><th class="text-right">Sent</th><th class="text-right">Used</th><th class="text-right">Returned</th><th class="text-right">Lost</th><th class="text-right">With the job worker</th><th class="text-right">Per unit made</th></tr></thead>
                <tbody>
                    @foreach ($f['lines'] as $l)
                        <tr wire:key="jwm-{{ $l['id'] }}">
                            <td class="font-medium text-slate-900">{{ $l['item_name'] }}</td>
                            <td class="text-right tabular-nums">{{ $qty($l['planned']) }}</td>
                            <td class="text-right tabular-nums">{{ $qty($l['sent']) }}@if (bccomp($l['sent'], '0', 3) > 0)<span class="block text-xs text-slate-500">{{ $money($l['sent_value']) }}</span>@endif</td>
                            <td class="text-right tabular-nums">{{ $qty($l['consumed']) }}</td>
                            <td class="text-right tabular-nums">{{ $qty($l['returned']) }}</td>
                            <td class="text-right tabular-nums">{{ $qty($l['wasted']) }}</td>
                            <td class="text-right font-semibold tabular-nums">{{ $qty($l['with_worker']) }}@if (bccomp($l['with_worker'], '0', 3) > 0)<span class="block text-xs font-normal text-slate-500">{{ $money($l['with_worker_value']) }}</span>@endif</td>
                            <td class="text-right tabular-nums text-slate-600">{{ $qty($l['per_output']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($canMove && $order->canSend())
        <section class="card" aria-labelledby="jw-send">
            <div class="card-header"><h2 id="jw-send" class="text-sm font-semibold text-slate-900">Send material</h2></div>
            <form wire:submit="sendMaterial" class="card-body space-y-3">
                <p class="text-sm text-slate-600">It leaves stock at {{ $order->location?->name }} now, at its average cost, and travels on a numbered delivery challan you can print. Up to the planned quantity plus the company’s tolerance.</p>
                @error('lines')<p class="error" role="alert">{{ $message }}</p>@enderror
                @error('entry')<p class="error" role="alert">{{ $message }}</p>@enderror
                @foreach ($f['lines'] as $l)
                    <div class="grid gap-2 sm:grid-cols-[2fr_1fr_2fr]" wire:key="jws-{{ $l['id'] }}">
                        <div class="text-sm text-slate-800">{{ $l['item_name'] }} <span class="text-xs text-slate-500">(up to {{ $qty($l['may_send']) }} more)</span></div>
                        <div>
                            <label for="jws-qty-{{ $l['id'] }}" class="sr-only">Quantity of {{ $l['item_name'] }} to send</label>
                            <input id="jws-qty-{{ $l['id'] }}" type="text" inputmode="decimal" wire:model="sendLines.{{ $l['id'] }}.quantity" class="input" placeholder="Quantity" autocomplete="off">
                            @error("lines.{$l['id']}.quantity")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            @if (isset($sendBatches[$l['id']]))
                                <label for="jws-batch-{{ $l['id'] }}" class="sr-only">Batch of {{ $l['item_name'] }}</label>
                                <select id="jws-batch-{{ $l['id'] }}" wire:model="sendLines.{{ $l['id'] }}.batch_id" class="input">
                                    <option value="">Choose the batch…</option>
                                    @foreach ($sendBatches[$l['id']] as $bid => $label)<option value="{{ $bid }}">{{ $label }}</option>@endforeach
                                </select>
                                @error("lines.{$l['id']}.batch_id")<p class="error">{{ $message }}</p>@enderror
                            @endif
                        </div>
                    </div>
                @endforeach
                <div class="flex justify-end"><button type="submit" class="btn-primary" wire:loading.attr="disabled">Send and make the challan</button></div>
            </form>
        </section>
    @endif

    @if ($canMove && $order->state === 'sent')
        <section class="card" aria-labelledby="jw-receive">
            <div class="card-header"><h2 id="jw-receive" class="text-sm font-semibold text-slate-900">Receive from the job worker</h2></div>
            <form wire:submit="receiveGoods" class="card-body space-y-4">
                <p class="text-sm text-slate-600">Good units go into stock at the material they used plus the job charge. Rejects use material and go nowhere. Material returned unused goes back into stock at its sending cost; material the job worker lost is written off. The material sent can make up to <strong>{{ $qty($f['may_receive']) }}</strong> more units.</p>
                @error('entry')<p class="error" role="alert">{{ $message }}</p>@enderror
                <div class="grid gap-3 sm:grid-cols-3">
                    <div>
                        <label for="jwr-good" class="label">Good units received</label>
                        <input id="jwr-good" type="text" inputmode="decimal" wire:model="goodQuantity" class="input" autocomplete="off">
                        @error('good_quantity')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="jwr-rej" class="label">Rejected</label>
                        <input id="jwr-rej" type="text" inputmode="decimal" wire:model="rejectedQuantity" class="input" autocomplete="off">
                        @error('rejected_quantity')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="jwr-doc" class="label">Job worker’s challan / invoice no.</label>
                        <input id="jwr-doc" type="text" wire:model="documentNo" class="input" maxlength="60" autocomplete="off">
                        @error('document_no')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-3">
                        <label for="jwr-reason" class="label">Why rejected <span class="font-normal text-slate-500">(when any are)</span></label>
                        <input id="jwr-reason" type="text" wire:model="rejectReason" class="input" maxlength="300" autocomplete="off">
                        @error('reject_reason')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    @if ($tracked)
                        <div>
                            <label for="jwr-batch" class="label">Batch number</label>
                            <input id="jwr-batch" type="text" wire:model="batchNo" class="input" autocomplete="off">
                            @error('batch_no')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="jwr-mfg" class="label">Made on</label>
                            <input id="jwr-mfg" type="date" wire:model="mfgDate" class="input">
                            @error('mfg_date')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="jwr-exp" class="label">Expires</label>
                            <input id="jwr-exp" type="date" wire:model="expiryDate" class="input">
                            @error('expiry_date')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    @endif
                </div>

                <div class="space-y-2">
                    <p class="text-sm font-medium text-slate-800">Material back unused, or lost <span class="font-normal text-slate-500">(optional)</span></p>
                    @foreach ($f['lines'] as $l)
                        @if (bccomp($l['sent'], '0', 3) > 0)
                            <div class="grid gap-2 sm:grid-cols-[2fr_1fr_2fr_1fr]" wire:key="jwr-{{ $l['id'] }}">
                                <div class="text-sm text-slate-800">{{ $l['item_name'] }} <span class="text-xs text-slate-500">({{ $qty($l['with_worker']) }} with the job worker)</span></div>
                                <div>
                                    <label for="jwr-ret-{{ $l['id'] }}" class="sr-only">Returned unused</label>
                                    <input id="jwr-ret-{{ $l['id'] }}" type="text" inputmode="decimal" wire:model="returned.{{ $l['id'] }}.quantity" class="input" placeholder="Returned" autocomplete="off">
                                    @error("returned.{$l['id']}.quantity")<p class="error">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    @if ($l['batches'] !== [])
                                        <label for="jwr-rb-{{ $l['id'] }}" class="sr-only">Batch it comes back into</label>
                                        <select id="jwr-rb-{{ $l['id'] }}" wire:model="returned.{{ $l['id'] }}.batch_id" class="input">
                                            <option value="">Batch it was sent from…</option>
                                            @foreach ($l['batches'] as $bid)<option value="{{ $bid }}">{{ $sentBatchNames[$bid] ?? $bid }}</option>@endforeach
                                        </select>
                                        @error("returned.{$l['id']}.batch_id")<p class="error">{{ $message }}</p>@enderror
                                    @endif
                                </div>
                                <div>
                                    <label for="jwr-lost-{{ $l['id'] }}" class="sr-only">Lost at the job worker</label>
                                    <input id="jwr-lost-{{ $l['id'] }}" type="text" inputmode="decimal" wire:model="wasted.{{ $l['id'] }}" class="input" placeholder="Lost" autocomplete="off">
                                    @error("wasted.{$l['id']}")<p class="error">{{ $message }}</p>@enderror
                                </div>
                            </div>
                        @endif
                    @endforeach
                </div>
                <div class="flex justify-end"><button type="submit" class="btn-primary" wire:loading.attr="disabled">Record the receipt</button></div>
            </form>
        </section>
    @endif

    <section class="card" aria-labelledby="jw-entries">
        <div class="card-header"><h2 id="jw-entries" class="text-sm font-semibold text-slate-900">Challans and receipts</h2></div>
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($entries as $e)
                <li class="px-5 py-3" wire:key="jwe-{{ $e->id }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p class="font-medium text-slate-900">
                            @if ($e->kind === 'dispatch')Challan {{ $e->challan_no }}@else Receipt @if ($e->document_no)<span class="font-normal text-slate-500">(their no. {{ $e->document_no }})</span>@endif @endif
                            <span class="font-normal text-slate-500">· {{ $e->recorded_at->format('d-m-Y H:i') }} · {{ $e->recorder?->name }}</span>
                        </p>
                        @if ($e->kind === 'dispatch')<a href="{{ route('job-work.challan', $e->id) }}" class="btn-secondary btn-sm">Challan PDF</a>@endif
                    </div>
                    <p class="mt-1 text-slate-600">
                        @if (bccomp((string) $e->good_quantity, '0', 3) > 0){{ $qty($e->good_quantity) }} good at {{ $money($e->unit_cost) }} each (job charge {{ $money($e->charge_amount) }})@if ($e->batch) into batch {{ $e->batch->batch_no }}@endif. @endif
                        @if (bccomp((string) $e->rejected_quantity, '0', 3) > 0){{ $qty($e->rejected_quantity) }} rejected: {{ $e->reject_reason }}. @endif
                        @foreach ($e->movements as $m){{ $qty($m->quantity) }} {{ $m->line?->item_name }} {{ $movementLabels[$m->movement] ?? $m->movement }}@if ($m->batch) (batch {{ $m->batch->batch_no }})@endif · {{ $money($m->value) }}@if (! $loop->last); @endif @endforeach
                    </p>
                </li>
            @empty
                <li class="px-5 py-6 text-center text-slate-500">Nothing has been sent yet.</li>
            @endforelse
        </ul>
    </section>

    @if ($order->state === 'completed' || $order->state === 'cancelled')
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">{{ $order->state === 'completed' ? 'Completed '.$order->completed_at?->format('d-m-Y') : 'Cancelled '.$order->cancelled_at?->format('d-m-Y') }}@if ($order->completion_note || $order->cancel_reason): {{ $order->completion_note ?? $order->cancel_reason }}@endif</div>
    @endif

    <livewire:documents.panel type="job_work_order" :id="$order->id" :key="'docs-'.$order->id" />

    @if ($history->isNotEmpty())
        <section class="card" aria-labelledby="jw-hist">
            <div class="card-header"><h2 id="jw-hist" class="text-sm font-semibold text-slate-900">Audit trail</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($history as $h)
                    <li class="flex justify-between gap-3 px-5 py-2" wire:key="jwh-{{ $h->id }}"><span class="text-slate-800">{{ ucfirst((string) $h->event) }} by {{ $h->causer?->name ?? 'the system' }}</span><span class="tabular-nums text-slate-500">{{ $h->created_at?->format('d-m-Y H:i') }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($dialog !== '')
        <div class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4" role="dialog" aria-modal="true" aria-labelledby="jw-dialog">
            <div class="card w-full max-w-lg">
                <div class="card-header"><h2 id="jw-dialog" class="text-sm font-semibold text-slate-900">{{ $dialog === 'cancel' ? 'Cancel the order' : 'Complete the order' }}</h2></div>
                <div class="card-body space-y-3">
                    @if ($dialog === 'complete')
                        <p class="text-sm text-slate-600">Everything sent must be accounted for: made into good or rejected units, returned, or lost. @if (! $f['accounted'])<strong class="text-amber-800">Some material is still with the job worker.</strong> Record it on a receipt, or write it off here with a reason.@endif</p>
                        @if (! $f['accounted'])
                            <label class="flex items-center gap-2 text-sm text-slate-800"><input type="checkbox" wire:model.live="writeOff"> Write off what is still with the job worker ({{ $money($f['with_worker_value']) }})</label>
                        @endif
                    @endif
                    <div>
                        <label for="jw-note" class="label">{{ $dialog === 'cancel' ? 'Why is it cancelled?' : 'Note' }}</label>
                        <textarea id="jw-note" wire:model="note" rows="3" class="input"></textarea>
                        @error('note')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    @error('workflow')<p class="error" role="alert">{{ $message }}</p>@enderror
                </div>
                <div class="flex justify-end gap-2 border-t border-slate-100 px-5 py-3">
                    <button type="button" wire:click="closeDialog" class="btn-ghost">Back</button>
                    <button type="button" wire:click="finishOrder" class="btn-primary">{{ $dialog === 'cancel' ? 'Cancel the order' : 'Complete' }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
