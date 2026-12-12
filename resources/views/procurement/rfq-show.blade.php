@php
    use App\Modules\Procurement\Models\Rfq;
    use App\Modules\Procurement\Models\RfqSupplier;
    use App\Modules\Shared\Support\Format;
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $rate = fn ($v) => $v === null ? '—' : Format::number((string) $v, bccomp(bcmod((string) $v, '0.01', 4), '0', 4) === 0 ? 2 : 4);   // paise, or all four places when they matter
    $suppliers = $compared['suppliers'];
    $lines = $compared['lines'];
    $badge = ['invited' => 'bg-amber-100 text-amber-800', 'quoted' => 'bg-emerald-100 text-emerald-800', 'declined' => 'bg-slate-200 text-slate-700'];
@endphp
<div class="mx-auto max-w-6xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('procurement.rfqs.index') }}" wire:navigate class="hover:text-brand-700">Supplier quotations</a> › {{ $rfq->location?->name }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">Request <span class="font-mono">{{ $rfq->rfq_number }}</span></h1>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                <span class="badge {{ match ($rfq->state) { 'sent' => 'bg-sky-100 text-sky-800', 'awarded' => 'bg-emerald-100 text-emerald-800', 'cancelled' => 'bg-slate-200 text-slate-700', default => 'bg-amber-100 text-amber-800' } }}">{{ Rfq::STATES[$rfq->state] ?? $rfq->state }}</span>
                <span class="tabular-nums text-slate-600">Made {{ $rfq->rfq_date->format('d-m-Y') }} by {{ $rfq->maker?->name }} · answers by {{ $rfq->reply_by->format('d-m-Y') }}{{ $rfq->needed_by ? ' · goods needed by '.$rfq->needed_by->format('d-m-Y') : '' }}</span>
                @if ($rfq->requisition)
                    <span class="text-slate-600">· for requisition <a href="{{ route('procurement.requisitions.show', $rfq->requisition->id) }}" wire:navigate class="font-mono text-xs text-brand-700 hover:underline">{{ $rfq->requisition->requisition_number }}</a></span>
                @endif
            </div>
            @if ($rfq->terms)<p class="mt-2 max-w-3xl whitespace-pre-line text-sm text-slate-700">{{ $rfq->terms }}</p>@endif
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canSend) <button type="button" wire:click="sendRequest" class="btn-primary">Send to suppliers</button> @endif
            @if ($canEdit) <a href="{{ route('procurement.rfqs.edit', $rfq) }}" wire:navigate class="btn-secondary">Edit</a> @endif
            @if ($canCancel) <button type="button" wire:click="askCancel" class="btn-ghost text-rose-600">Cancel it…</button> @endif
        </div>
    </div>

    <x-status />
    @error('workflow')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @if ($rfq->isCancelled())
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">Cancelled{{ $rfq->cancelled_at ? ' on '.$rfq->cancelled_at->format('d-m-Y') : '' }}: {{ $rfq->cancel_reason }}</div>
    @endif

    {{-- the suppliers asked, and what each answered --}}
    <section class="card" aria-labelledby="s-sup">
        <div class="card-header"><h2 id="s-sup" class="text-sm font-semibold text-slate-900">Suppliers asked</h2></div>
        @if ($suppliers === [])
            <p class="card-body text-sm text-slate-500">Nobody yet: edit the request to choose the suppliers to ask.</p>
        @else
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($suppliers as $s)
                    <li class="flex flex-wrap items-start justify-between gap-3 px-5 py-3" wire:key="sup-{{ $s['id'] }}">
                        <div class="min-w-0">
                            <p class="font-medium text-slate-900">{{ $s['name'] }}
                                <span class="badge {{ $badge[$s['state']] ?? '' }}">{{ RfqSupplier::STATES[$s['state']] ?? $s['state'] }}</span>
                                @if ($s['expired']) <span class="badge bg-rose-100 text-rose-800">Quotation expired</span> @endif
                                @if ($s['late']) <span class="badge bg-slate-100 text-slate-700">Came in late</span> @endif
                            </p>
                            <p class="mt-0.5 text-xs text-slate-500">
                                Vendor grade {{ $s['grade'] ?? '—' }}{{ $s['score'] !== null ? ' ('.$s['score'].')' : '' }}
                                @if ($s['state'] === 'quoted')
                                    · {{ $s['quote_reference'] ? 'ref. '.$s['quote_reference'].' · ' : '' }}dated {{ \Illuminate\Support\Carbon::parse($s['quote_date'])->format('d-m-Y') }}
                                    · {{ $s['valid_until'] ? 'valid until '.\Illuminate\Support\Carbon::parse($s['valid_until'])->format('d-m-Y') : 'no validity given' }}
                                    · {{ $s['lines_quoted'] }} of {{ count($lines) }} lines, ₹ {{ Format::number($s['total'], 2) }}
                                    {{ $s['payment_terms'] ? '· payment: '.$s['payment_terms'] : '' }}
                                @elseif ($s['state'] === 'declined')
                                    · {{ $s['decline_reason'] }}
                                @endif
                            </p>
                            @if ($s['remarks'] && $s['state'] === 'quoted')<p class="mt-0.5 text-xs text-slate-600">{{ $s['remarks'] }}</p>@endif
                            @if ($s['purchase_order_id'] !== null && $orders->firstWhere('id', $s['purchase_order_id']))
                                <p class="mt-1 text-xs">Ordered on <a href="{{ route('procurement.orders.show', $s['purchase_order_id']) }}" wire:navigate class="font-mono font-medium text-brand-700 hover:underline">{{ $orders->firstWhere('id', $s['purchase_order_id'])->po_number }}</a></p>
                            @endif
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <a href="{{ route('procurement.rfqs.pdf', [$rfq->id, $s['id']]) }}" class="btn-secondary btn-sm">Request PDF</a>
                            @if ($canQuote)
                                <button type="button" wire:click="startQuote({{ $s['id'] }})" class="btn-secondary btn-sm">{{ $s['state'] === 'quoted' ? 'Change quotation' : 'Record quotation' }}</button>
                                @if ($s['state'] !== 'declined') <button type="button" wire:click="startDecline({{ $s['id'] }})" class="btn-ghost btn-sm">Did not quote…</button> @endif
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($canInvite)
            <div class="border-t border-slate-100 px-5 py-3">
                <label for="rfq-invite" class="label">Ask another supplier</label>
                <input id="rfq-invite" type="search" wire:model.live.debounce.300ms="supplierSearch" class="input max-w-md" autocomplete="off" placeholder="Name or code…">
                @error('supplier')<p class="error">{{ $message }}</p>@enderror
                @if ($supplierResults->isNotEmpty())
                    <ul class="mt-1 max-w-md divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                        @foreach ($supplierResults as $hit)
                            <li><button type="button" wire:click="inviteSupplier({{ $hit->id }})" class="block min-h-7 w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $hit->name }}</button></li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
    </section>

    {{-- the comparison: one row per line, one column per supplier that quoted --}}
    <section class="card" aria-labelledby="s-cmp">
        <div class="card-header flex-wrap gap-2">
            <h2 id="s-cmp" class="text-sm font-semibold text-slate-900">{{ $quotedSuppliers === [] ? 'Items' : 'Comparison' }}</h2>
            @if ($canAward && $quotedSuppliers !== []) <button type="button" wire:click="chooseLowest" class="btn-secondary btn-sm">Choose the lowest for every line</button> @endif
        </div>
        @error('choices')<p class="error px-5 pt-3">{{ $message }}</p>@enderror
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>#</th><th>Item</th><th class="text-right">Quantity</th>
                        <th class="text-right">Our cost (₹/unit)</th><th class="text-right">Last ordered at</th>
                        @foreach ($quotedSuppliers as $s)<th class="text-right">{{ $s['name'] }}<span class="block text-xs font-normal text-slate-500">grade {{ $s['grade'] ?? '—' }}</span></th>@endforeach
                        @if ($canAward)<th>Order from</th>@endif
                        @if ($rfq->isAwarded())<th>Chosen</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lines as $lineId => $line)
                        <tr wire:key="cl-{{ $lineId }}">
                            <td class="tabular-nums text-slate-500">{{ $line['line_no'] }}</td>
                            <td class="font-medium text-slate-900">{{ $line['item_name'] }}</td>
                            <td class="text-right tabular-nums">{{ $qty($line['quantity']) }} {{ $line['unit_code'] }}</td>
                            <td class="text-right tabular-nums text-slate-600">{{ $rate($line['book_rate']) }}</td>
                            <td class="text-right tabular-nums text-slate-600">{{ $rate($line['last_rate']) }}</td>
                            @foreach ($quotedSuppliers as $sid => $s)
                                @php $q = $line['quotes'][$sid] ?? null; @endphp
                                <td class="text-right tabular-nums {{ $q && $q['lowest'] ? 'bg-emerald-50' : '' }}">
                                    @if ($q === null)
                                        <span class="text-slate-400">not quoted</span>
                                    @else
                                        <span class="{{ $q['valid'] ? 'font-semibold text-slate-900' : 'text-slate-400 line-through' }}">₹ {{ $rate($q['rate']) }}</span>
                                        @if ($q['lowest'])<span class="badge bg-emerald-100 text-emerald-800">Lowest</span>@elseif ($q['above_percent'] !== null)<span class="text-xs text-slate-500">+{{ $q['above_percent'] }}%</span>@endif
                                        <span class="block text-xs text-slate-500">₹ {{ Format::number($q['amount'], 2) }}{{ $q['lead_time_days'] !== null ? ' · '.$q['lead_time_days'].' days' : '' }}</span>
                                        @if ($q['late'])<span class="block text-xs text-amber-700">arrives after it is needed</span>@endif
                                        @if ($q['remarks'])<span class="block text-xs text-slate-500">{{ $q['remarks'] }}</span>@endif
                                    @endif
                                </td>
                            @endforeach
                            @if ($canAward)
                                <td class="min-w-48">
                                    <label for="ch-{{ $lineId }}" class="sr-only">Order line {{ $line['line_no'] }} from</label>
                                    <select id="ch-{{ $lineId }}" wire:model.live="choices.{{ $lineId }}" class="input">
                                        <option value="">Not now</option>
                                        @foreach ($line['quotes'] as $sid => $q)
                                            @if ($q['valid'])<option value="{{ $sid }}">{{ $suppliers[$sid]['name'] }} · ₹ {{ $rate($q['rate']) }}</option>@endif
                                        @endforeach
                                    </select>
                                    @error("choices.$lineId")<p class="error">{{ $message }}</p>@enderror
                                    @php $chosen = $choices[$lineId] ?? ''; @endphp
                                    @if ($chosen !== '' && ! in_array((int) $chosen, $line['lowest_suppliers'], true))
                                        <label for="re-{{ $lineId }}" class="label mt-2">Why not the lowest?</label>
                                        <textarea id="re-{{ $lineId }}" rows="2" wire:model="reasons.{{ $lineId }}" class="input" maxlength="500" placeholder="Quality, delivery date, the supplier's record…"></textarea>
                                    @endif
                                    @error("reasons.$lineId")<p class="error">{{ $message }}</p>@enderror
                                </td>
                            @endif
                            @if ($rfq->isAwarded())
                                <td>
                                    @if ($line['awarded_rfq_supplier_id'] !== null)
                                        {{ $suppliers[$line['awarded_rfq_supplier_id']]['name'] ?? '' }} · ₹ {{ $rate($line['awarded_rate']) }}
                                        @if ($line['award_reason'])<span class="block text-xs text-slate-500">Not the lowest: {{ $line['award_reason'] }}</span>@endif
                                    @else
                                        <span class="text-slate-400">not ordered</span>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($quotedSuppliers !== [])
            <p class="border-t border-slate-100 px-5 py-3 text-sm text-slate-600">
                Every line at its lowest valid price: <span class="font-semibold tabular-nums text-slate-900">₹ {{ Format::number($compared['lowest_total'], 2) }}</span>
                @if ($compared['lines_without_quote'] > 0) · {{ $compared['lines_without_quote'] }} line(s) without a valid quotation @endif
                <span class="block text-xs text-slate-500">Prices are per unit of the line, before GST. An expired quotation is struck through and cannot be chosen. Our cost is the item’s cost on the books; the vendor grade is the last 365 days.</span>
            </p>
        @endif
        @if ($canAward && $quotedSuppliers !== [])
            <div class="flex flex-wrap items-center justify-end gap-3 border-t border-slate-200 px-5 py-3">
                @error('award')<p class="error mr-auto" role="alert">{{ $message }}</p>@enderror
                <span class="text-xs text-slate-500">One draft purchase order is made per supplier chosen; lines left on “Not now” are not ordered.</span>
                <button type="button" wire:click="awardAndOrder" wire:loading.attr="disabled" class="btn-primary">Make purchase orders</button>
            </div>
        @endif
    </section>

    @if ($orders->isNotEmpty())
        <section class="card" aria-labelledby="s-orders">
            <div class="card-header"><h2 id="s-orders" class="text-sm font-semibold text-slate-900">Purchase orders made</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($orders as $o)
                    <li class="flex flex-wrap items-baseline justify-between gap-2 px-5 py-2.5" wire:key="po-{{ $o->id }}">
                        <span><a href="{{ route('procurement.orders.show', $o->id) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $o->po_number }}</a> · {{ $o->supplier_name }} · {{ $o->state === 'cancelled' ? 'cancelled' : $o->approval_status }}</span>
                        <span class="tabular-nums text-slate-600">₹ {{ Format::number($o->total_amount, 2) }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($history->isNotEmpty())
        <section class="card" aria-labelledby="s-hist">
            <div class="card-header"><h2 id="s-hist" class="text-sm font-semibold text-slate-900">Audit trail</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($history as $entry)
                    <li class="flex justify-between gap-3 px-5 py-2" wire:key="h-{{ $entry->id }}"><span>{{ str_replace('_', ' ', ucfirst((string) ($entry->event ?? $entry->description))) }}{{ data_get($entry->properties, 'supplier') ? ' · '.data_get($entry->properties, 'supplier') : '' }} · {{ $entry->causer?->name ?? 'System' }}</span><span class="tabular-nums text-xs text-slate-500">{{ $entry->created_at?->format('d-m-Y H:i') }}</span></li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($quoting > 0)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="q-title">
            <form wire:submit="saveQuote" class="card w-full max-w-3xl" novalidate>
                <div class="card-header"><h2 id="q-title" class="text-sm font-semibold text-slate-900">Quotation from {{ $quotingName }}</h2></div>
                <div class="card-body space-y-4">
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div>
                            <label for="q-ref" class="label">Their reference</label>
                            <input id="q-ref" type="text" wire:model="quote.quote_reference" class="input" maxlength="60" autocomplete="off">
                            @error('quote.quote_reference')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="q-date" class="label">Dated</label>
                            <input id="q-date" type="date" wire:model="quote.quote_date" class="input">
                            @error('quote.quote_date')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="q-valid" class="label">Valid until</label>
                            <input id="q-valid" type="date" wire:model="quote.valid_until" class="input">
                            @error('quote.valid_until')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    @error('quote.lines')<p class="error">{{ $message }}</p>@enderror
                    <div class="space-y-3">
                        @foreach ($rfq->items as $line)
                            <div class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-12" wire:key="ql-{{ $line->id }}">
                                <p class="text-sm font-medium text-slate-900 sm:col-span-4">{{ $line->line_no }}. {{ $line->item_name }}<span class="block text-xs font-normal text-slate-500">{{ $qty($line->quantity) }} {{ $line->unit?->code }}</span></p>
                                <div class="sm:col-span-3">
                                    <label for="ql{{ $line->id }}-r" class="label">Price per {{ $line->unit?->code }} (₹)</label>
                                    <input id="ql{{ $line->id }}-r" type="text" inputmode="decimal" wire:model="quote.lines.{{ $line->id }}.rate" class="input tabular-nums" autocomplete="off" placeholder="blank = not quoted">
                                    @error("quote.lines.{$line->id}.rate")<p class="error">{{ $message }}</p>@enderror
                                </div>
                                <div class="sm:col-span-2">
                                    <label for="ql{{ $line->id }}-l" class="label">Lead time (days)</label>
                                    <input id="ql{{ $line->id }}-l" type="text" inputmode="numeric" wire:model="quote.lines.{{ $line->id }}.lead_time_days" class="input tabular-nums" autocomplete="off">
                                    @error("quote.lines.{$line->id}.lead_time_days")<p class="error">{{ $message }}</p>@enderror
                                </div>
                                <div class="sm:col-span-3">
                                    <label for="ql{{ $line->id }}-n" class="label">Note</label>
                                    <input id="ql{{ $line->id }}-n" type="text" wire:model="quote.lines.{{ $line->id }}.remarks" class="input" maxlength="300" autocomplete="off">
                                    @error("quote.lines.{$line->id}.remarks")<p class="error">{{ $message }}</p>@enderror
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label for="q-pay" class="label">Payment terms</label>
                            <input id="q-pay" type="text" wire:model="quote.payment_terms" class="input" maxlength="300" autocomplete="off">
                            @error('quote.payment_terms')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="q-rem" class="label">Other conditions</label>
                            <input id="q-rem" type="text" wire:model="quote.remarks" class="input" maxlength="500" autocomplete="off">
                            @error('quote.remarks')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Close</button>
                    <button type="submit" class="btn-primary" wire:loading.attr="disabled">Save the quotation</button>
                </div>
            </form>
        </div>
    @endif

    @if ($declining > 0)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="d-title">
            <form wire:submit="saveDecline" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="d-title" class="text-sm font-semibold text-slate-900">{{ $decliningName }} did not quote</h2></div>
                <div class="card-body">
                    <label for="d-reason" class="label">What did they say?</label>
                    <textarea id="d-reason" rows="3" wire:model="declineReason" class="input" maxlength="300"></textarea>
                    @error('reason')<p class="error">{{ $message }}</p>@enderror
                    <p class="mt-2 text-xs text-slate-500">Any prices recorded for this supplier are taken off the comparison.</p>
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Back</button>
                    <button type="submit" class="btn-primary">Record it</button>
                </div>
            </form>
        </div>
    @endif

    @if ($cancelling)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="c-title">
            <form wire:submit="confirmCancel" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="c-title" class="text-sm font-semibold text-slate-900">Cancel request {{ $rfq->rfq_number }}</h2></div>
                <div class="card-body">
                    <label for="c-reason" class="label">Why?</label>
                    <textarea id="c-reason" rows="3" wire:model="cancelReason" class="input" maxlength="500"></textarea>
                    @error('reason')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Keep it</button>
                    <button type="submit" class="btn-primary">Cancel it</button>
                </div>
            </form>
        </div>
    @endif
</div>
