@php
    use App\Modules\Shared\Support\Format;
    use App\Modules\Tenders\Enums\TenderStage;
    use App\Modules\Tenders\Models\Tender;
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $rate = fn ($v) => $v === null ? '—' : Format::number($v, 2);
    $moveLabels = [
        'preparing' => 'Start preparing the bid', 'submitted' => 'Record the bid as submitted', 'technical' => 'Under technical evaluation', 'financial' => 'Price bids opened…',
        'won' => 'Won — record the supply order…', 'lost' => 'Lost…', 'disqualified' => 'Disqualified…', 'no_bid' => 'Not bidding…', 'cancelled' => 'Cancelled by the buyer…',
    ];
@endphp
<div class="mx-auto max-w-6xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('tenders.index') }}" wire:navigate class="hover:text-brand-700">Tenders</a> › {{ $tender->location?->name }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">Tender <span class="font-mono">{{ $tender->tender_number }}</span></h1>
            <p class="mt-1 max-w-3xl text-sm text-slate-700">{{ $tender->title }}</p>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                <span class="badge {{ $tender->stage->badge() }}">{{ $tender->stage->label() }}</span>
                <span class="badge {{ $tender->approval_status->badge() }}">Bid {{ mb_strtolower($tender->approval_status->label()) }}</span>
                <span class="badge {{ $tender->isGovernment() ? 'bg-sky-100 text-sky-800' : 'bg-violet-100 text-violet-800' }}">{{ $tender->isGovernment() ? 'Government' : 'Private' }}</span>
                @if ($tender->our_rank) <span class="badge bg-slate-100 text-slate-800">We were L{{ $tender->our_rank }}</span> @endif
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canEdit) <a href="{{ route('tenders.edit', $tender) }}" wire:navigate class="btn-secondary">Change the bid</a> @endif
            @if ($canReopen) <button type="button" wire:click="startReopen" class="btn-secondary">Re-open for changes…</button> @endif
        </div>
    </div>

    <x-status />
    @error('work')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @if ($moves !== [])
        <section class="card" aria-labelledby="s-next">
            <div class="card-header"><h2 id="s-next" class="text-sm font-semibold text-slate-900">Next step</h2></div>
            <div class="card-body flex flex-wrap gap-2">
                @foreach ($moves as $to)
                    <button type="button" wire:click="startMove('{{ $to->value }}')" class="{{ in_array($to, [TenderStage::NoBid, TenderStage::Cancelled, TenderStage::Lost, TenderStage::Disqualified], true) ? 'btn-ghost text-rose-600' : 'btn-primary' }}">{{ $moveLabels[$to->value] }}</button>
                @endforeach
            </div>
            @if (in_array(TenderStage::Submitted, $moves, true))
                <p class="border-t border-slate-100 px-5 py-3 text-xs text-slate-500">
                    To record the submission the bid must be approved{{ $tender->isApproved() ? ' (it is)' : '' }}, every required paper ticked{{ $papersMissing ? ' ('.$papersMissing.' still missing)' : ' (they are)' }},
                    the EMD paid or exempt and the tender fee paid.
                </p>
            @endif
        </section>
    @elseif ($tender->isPendingApproval())
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">The bid is waiting for approval. Nothing moves until it is decided.</div>
    @endif

    @if ($tender->stage->isFinal() && $tender->close_reason)
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">{{ $tender->stage->label() }} on {{ $tender->stage_at->format('d-m-Y') }}: {{ $tender->close_reason }}</div>
    @endif

    <div class="grid gap-5 lg:grid-cols-3">
        <section class="card lg:col-span-2" aria-labelledby="s-facts">
            <div class="card-header"><h2 id="s-facts" class="text-sm font-semibold text-slate-900">Buyer and dates</h2></div>
            <dl class="card-body grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                <div><dt class="text-slate-500">Tendering authority</dt><dd class="text-slate-900">{{ $tender->buyer_name }}@if ($tender->department) <span class="block text-xs text-slate-500">{{ $tender->department }}</span> @endif</dd></div>
                <div><dt class="text-slate-500">Kind of buyer</dt><dd>{{ Tender::BUYER_TYPES[$tender->buyer_type] ?? $tender->buyer_type }}</dd></div>
                <div><dt class="text-slate-500">Customer in our books</dt><dd>{{ $tender->buyer?->name ?? '—' }}</dd></div>
                <div><dt class="text-slate-500">City · place of supply</dt><dd>{{ $tender->buyer_city ?: '—' }} · state {{ $tender->place_of_supply }} ({{ $tender->supply_type === 'inter' ? 'IGST' : 'CGST + SGST' }})</dd></div>
                <div><dt class="text-slate-500">Published on</dt><dd>{{ Tender::PORTALS[$tender->portal] ?? $tender->portal }}@if ($tender->reference_no) <span class="block font-mono text-xs text-slate-600">{{ $tender->reference_no }}</span> @endif</dd></div>
                <div><dt class="text-slate-500">Handled by</dt><dd>{{ $tender->owner?->name ?? '—' }}</dd></div>
                <div><dt class="text-slate-500">Published · pre-bid</dt><dd class="tabular-nums">{{ $tender->published_on?->format('d-m-Y') ?? '—' }} · {{ $tender->prebid_at?->format('d-m-Y H:i') ?? '—' }}</dd></div>
                <div>
                    <dt class="text-slate-500">Bids close</dt>
                    <dd class="font-semibold tabular-nums {{ $tender->stage->isBeforeSubmission() && $tender->due_at->isFuture() && $tender->due_at->lessThan(now()->addDays(3)) ? 'text-amber-700' : 'text-slate-900' }}">
                        {{ $tender->due_at->format('d-m-Y H:i') }}
                        @if ($tender->stage->isBeforeSubmission()) <span class="font-normal text-slate-500">({{ $tender->due_at->diffForHumans() }})</span> @endif
                    </dd>
                </div>
                <div><dt class="text-slate-500">Technical bids open</dt><dd class="tabular-nums">{{ $tender->opens_at?->format('d-m-Y H:i') ?? '—' }}</dd></div>
                <div><dt class="text-slate-500">Submitted</dt><dd class="tabular-nums">{{ $tender->submitted_at?->format('d-m-Y H:i') ?? '—' }}</dd></div>
                @if ($tender->scope)
                    <div class="sm:col-span-2"><dt class="text-slate-500">Scope and conditions</dt><dd class="whitespace-pre-line text-slate-800">{{ $tender->scope }}</dd></div>
                @endif
            </dl>
        </section>

        <section class="card" aria-labelledby="s-money">
            <div class="card-header"><h2 id="s-money" class="text-sm font-semibold text-slate-900">Money</h2></div>
            <dl class="card-body space-y-3 text-sm">
                <div class="flex justify-between gap-3"><dt class="text-slate-500">Buyer’s estimate</dt><dd class="tabular-nums">{{ $tender->estimated_value === null ? '—' : '₹ '.Format::number($tender->estimated_value, 0) }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-slate-500">Our bid (with GST)</dt><dd class="font-semibold tabular-nums">₹ {{ Format::number($tender->bid_total, 2) }}</dd></div>
                <div class="border-t border-slate-100 pt-3">
                    <dt class="text-slate-500">EMD</dt>
                    <dd>
                        @if ($tender->emd_state === 'none') <span class="text-slate-500">Not asked</span>
                        @else
                            <span class="tabular-nums font-medium">₹ {{ Format::number($tender->emd_amount, 2) }}</span> · {{ Tender::EMD_MODES[$tender->emd_mode] ?? '—' }}
                            <span class="block text-xs text-slate-600">{{ Tender::EMD_STATES[$tender->emd_state] ?? $tender->emd_state }}{{ $tender->emd_paid_on ? ' · paid '.$tender->emd_paid_on->format('d-m-Y') : '' }}{{ $tender->emd_reference ? ' · '.$tender->emd_reference : '' }}{{ $tender->emd_valid_until ? ' · valid till '.$tender->emd_valid_until->format('d-m-Y') : '' }}{{ $tender->emd_closed_on ? ' · '.$tender->emd_state.' '.$tender->emd_closed_on->format('d-m-Y') : '' }}</span>
                            @if ($tender->emd_note) <span class="block text-xs text-slate-500">{{ $tender->emd_note }}</span> @endif
                        @endif
                        @if ($canEmd)
                            <div class="mt-2 flex flex-wrap gap-2">
                                @if ($tender->emd_state === 'to_pay') <button type="button" wire:click="startEmd('paid')" class="btn-secondary btn-sm">Record EMD paid…</button> @endif
                                @if ($tender->emd_state === 'paid' && $tender->stage->isFinal()) <button type="button" wire:click="startEmd('refunded')" class="btn-secondary btn-sm">EMD refunded…</button> @endif
                                @if ($tender->emd_state === 'paid') <button type="button" wire:click="startEmd('forfeited')" class="btn-ghost btn-sm text-rose-600">Forfeited…</button> @endif
                            </div>
                        @endif
                    </dd>
                </div>
                <div class="border-t border-slate-100 pt-3">
                    <dt class="text-slate-500">Tender fee</dt>
                    <dd>
                        @if (bccomp((string) $tender->tender_fee, '0', 2) <= 0) <span class="text-slate-500">None</span>
                        @else
                            <span class="tabular-nums">₹ {{ Format::number($tender->tender_fee, 2) }}</span> · {{ $tender->tender_fee_paid_on ? 'paid '.$tender->tender_fee_paid_on->format('d-m-Y') : 'not paid yet' }}
                            @if ($canWork && $tender->tender_fee_paid_on === null) <button type="button" wire:click="startEmd('fee')" class="btn-secondary btn-sm mt-2">Record fee paid…</button> @endif
                        @endif
                    </dd>
                </div>
                @if ($tender->stage === TenderStage::Won)
                    <div class="border-t border-slate-100 pt-3">
                        <dt class="text-slate-500">Supply order</dt>
                        <dd class="text-slate-900"><span class="font-mono text-xs">{{ $tender->award_reference }}</span> · {{ $tender->award_date?->format('d-m-Y') }}
                            <span class="block font-semibold tabular-nums text-emerald-700">₹ {{ Format::number($tender->award_value, 2) }}</span>
                            <span class="block text-xs text-slate-600">Deliver by {{ $tender->deliver_by?->format('d-m-Y') }}{{ $tender->pbg_amount ? ' · PBG ₹ '.Format::number($tender->pbg_amount, 0).' till '.$tender->pbg_valid_until?->format('d-m-Y') : '' }}</span>
                        </dd>
                    </div>
                @endif
                @if ($tender->l1_bidder && $tender->stage !== TenderStage::Won)
                    <div class="border-t border-slate-100 pt-3"><dt class="text-slate-500">L1 bidder</dt><dd>{{ $tender->l1_bidder }} · <span class="tabular-nums">₹ {{ Format::number($tender->l1_value, 2) }}</span></dd></div>
                @endif
            </dl>
        </section>
    </div>

    <section class="card" aria-labelledby="s-lines">
        <div class="card-header"><h2 id="s-lines" class="text-sm font-semibold text-slate-900">What we bid</h2></div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>#</th><th>Item · make and model</th><th class="text-right">Quantity</th><th class="text-right">Our rate (₹)</th><th class="text-right">GST %</th><th class="text-right">Amount with GST (₹)</th><th class="text-right">L1 rate (₹)</th></tr></thead>
                <tbody>
                    @forelse ($tender->items as $line)
                        <tr wire:key="tl-{{ $line->id }}">
                            <td class="tabular-nums text-slate-500">{{ $line->line_no }}</td>
                            <td class="font-medium text-slate-900">{{ $line->item_name }}
                                @if ($line->make_model) <span class="block text-xs font-normal text-slate-600">{{ $line->make_model }}</span> @endif
                                @if ($line->specification) <span class="block text-xs font-normal text-slate-500">{{ $line->specification }}</span> @endif
                            </td>
                            <td class="text-right tabular-nums">{{ $qty($line->quantity) }} {{ $line->unit?->code }}</td>
                            <td class="text-right tabular-nums">{{ $rate($line->rate) }}</td>
                            <td class="text-right tabular-nums">{{ $qty($line->gst_rate) }}</td>
                            <td class="text-right tabular-nums">{{ Format::number($line->total, 2) }}</td>
                            <td class="text-right tabular-nums">{{ $rate($line->l1_rate) }}@if (($p = $line->aboveL1Percent()) !== null && bccomp($p, '0', 1) > 0) <span class="block text-xs text-rose-600">we were {{ $p }} % higher</span> @endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-8 text-center text-slate-500">No items yet: change the bid to add what is asked for.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="border-t border-slate-100 px-5 py-3 text-sm text-slate-600">
            Before GST ₹ <span class="tabular-nums">{{ Format::number($tender->taxable_value, 2) }}</span> · GST ₹ <span class="tabular-nums">{{ Format::number($tender->tax_amount, 2) }}</span> ·
            <span class="font-semibold text-slate-900">Bid total ₹ <span class="tabular-nums">{{ Format::number($tender->bid_total, 2) }}</span></span>
        </p>
    </section>

    <div class="grid gap-5 lg:grid-cols-2">
        <section class="card" aria-labelledby="s-papers">
            <div class="card-header"><h2 id="s-papers" class="text-sm font-semibold text-slate-900">Papers for the bid</h2><span class="text-xs text-slate-500">{{ $tender->checklist->whereNotNull('done_at')->count() }} of {{ $tender->checklist->count() }} ready</span></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($tender->checklist as $line)
                    <li class="flex items-start justify-between gap-3 px-5 py-2" wire:key="tc-{{ $line->id }}">
                        <label class="flex min-h-7 items-start gap-2 {{ $line->required ? '' : 'text-slate-400' }}">
                            <input type="checkbox" class="mt-1" @checked($line->isDone()) @disabled(! $canWork) wire:click="tickPaper({{ $line->id }})">
                            <span>{{ $line->name }}@if ($line->isDone()) <span class="block text-xs text-slate-500">ready · {{ $line->doer?->name }} · {{ $line->done_at->format('d-m-Y') }}</span> @endif</span>
                        </label>
                        @if ($canWork)
                            <button type="button" wire:click="toggleRequired({{ $line->id }})" class="min-h-7 shrink-0 text-xs text-brand-700 hover:underline">{{ $line->required ? 'Not needed' : 'Needed' }}</button>
                        @else
                            <span class="shrink-0 text-xs text-slate-400">{{ $line->required ? '' : 'not needed' }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($canWork)
                <form wire:submit="addPaper" class="flex flex-wrap items-end gap-2 border-t border-slate-100 px-5 py-3" novalidate>
                    <div class="min-w-48 flex-1">
                        <label for="tc-new" class="label">Another paper</label>
                        <input id="tc-new" type="text" wire:model="paper" class="input" maxlength="150" autocomplete="off" placeholder="e.g. Installation and training certificate">
                        @error('paper')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <label class="flex min-h-7 items-center gap-2 text-sm"><input type="checkbox" wire:model="paperRequired"> Required</label>
                    <button type="submit" class="btn-secondary">Add</button>
                </form>
            @endif
        </section>

        <section class="card" aria-labelledby="s-bidders">
            <div class="card-header"><h2 id="s-bidders" class="text-sm font-semibold text-slate-900">Other bidders</h2></div>
            @if ($tender->bidders->isEmpty())
                <p class="px-5 py-4 text-sm text-slate-500">{{ $tender->stage->isBeforeSubmission() ? 'Known once the bids are opened.' : 'None recorded yet.' }}</p>
            @else
                <ul class="divide-y divide-slate-100 text-sm">
                    @foreach ($tender->bidders as $b)
                        <li class="flex items-start justify-between gap-3 px-5 py-2" wire:key="tb-{{ $b->id }}">
                            <span>{{ $b->rank ? 'L'.$b->rank.' · ' : '' }}<span class="font-medium text-slate-900">{{ $b->name }}</span>{{ $b->qualified ? '' : ' (not qualified)' }}
                                @if ($b->note) <span class="block text-xs text-slate-500">{{ $b->note }}</span> @endif</span>
                            <span class="flex shrink-0 items-center gap-3"><span class="tabular-nums">{{ $b->quoted_value === null ? '—' : '₹ '.Format::number($b->quoted_value, 2) }}</span>
                                @if ($canWork) <button type="button" wire:click="removeBidder({{ $b->id }})" wire:confirm="Remove {{ $b->name }}?" class="min-h-7 text-xs text-rose-600 hover:underline">Remove</button> @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($canWork && ! $tender->stage->isBeforeSubmission())
                <form wire:submit="addBidder" class="grid gap-2 border-t border-slate-100 px-5 py-3 sm:grid-cols-6" novalidate>
                    <div class="sm:col-span-3"><label for="tb-name" class="label">Firm</label><input id="tb-name" type="text" wire:model="bidder.name" class="input" maxlength="200" autocomplete="off">@error('bidder.name')<p class="error">{{ $message }}</p>@enderror</div>
                    <div class="sm:col-span-2"><label for="tb-value" class="label">Quoted (₹)</label><input id="tb-value" type="text" inputmode="decimal" wire:model="bidder.quoted_value" class="input tabular-nums" autocomplete="off">@error('bidder.quoted_value')<p class="error">{{ $message }}</p>@enderror</div>
                    <div><label for="tb-rank" class="label">Rank</label><input id="tb-rank" type="text" inputmode="numeric" wire:model="bidder.rank" class="input tabular-nums" autocomplete="off" placeholder="1">@error('bidder.rank')<p class="error">{{ $message }}</p>@enderror</div>
                    <label class="flex min-h-7 items-center gap-2 text-sm sm:col-span-3"><input type="checkbox" wire:model="bidder.qualified"> Technically qualified</label>
                    <div class="flex justify-end sm:col-span-3"><button type="submit" class="btn-secondary">Add bidder</button></div>
                </form>
            @endif
        </section>
    </div>

    <livewire:shared.approval-panel type="tender" :id="$tender->id" :key="'ap-'.$tender->id" />

    <livewire:documents.panel type="tender" :id="$tender->id" :key="'docs-tender-'.$tender->id" />

    <section class="card" aria-labelledby="s-stages">
        <div class="card-header"><h2 id="s-stages" class="text-sm font-semibold text-slate-900">How it went</h2></div>
        <ul class="divide-y divide-slate-100 text-sm">
            @foreach ($tender->stageHistory as $e)
                <li class="flex flex-wrap justify-between gap-2 px-5 py-2" wire:key="ts-{{ $e->id }}">
                    <span>{{ $e->to_stage->label() }}{{ $e->note ? ' — '.$e->note : '' }} <span class="text-slate-500">· {{ $e->user?->name ?? 'System' }}</span></span>
                    <span class="tabular-nums text-xs text-slate-500">{{ $e->created_at->format('d-m-Y H:i') }}</span>
                </li>
            @endforeach
        </ul>
    </section>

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

    @if ($moving !== '')
        @php $to = TenderStage::from($moving); @endphp
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="m-title">
            <form wire:submit="confirmMove" class="card w-full max-w-2xl" novalidate>
                <div class="card-header"><h2 id="m-title" class="text-sm font-semibold text-slate-900">{{ $tender->tender_number }}: {{ $to->label() }}</h2></div>
                <div class="card-body space-y-4">
                    @error('step')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

                    @if ($to === TenderStage::Submitted)
                        <div>
                            <label for="m-sub" class="label">Submitted on the portal at</label>
                            <input id="m-sub" type="datetime-local" wire:model="step.submitted_at" class="input max-w-xs">
                            @error('submitted_at')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    @endif

                    @if ($to === TenderStage::Financial)
                        <div class="grid gap-3 sm:grid-cols-3">
                            <div><label for="m-rank" class="label">Our rank (1 = L1)</label><input id="m-rank" type="text" inputmode="numeric" wire:model="step.our_rank" class="input tabular-nums">@error('our_rank')<p class="error">{{ $message }}</p>@enderror</div>
                            <div><label for="m-l1" class="label">L1 bidder (if not us)</label><input id="m-l1" type="text" wire:model="step.l1_bidder" class="input" maxlength="200">@error('l1_bidder')<p class="error">{{ $message }}</p>@enderror</div>
                            <div><label for="m-l1v" class="label">L1 total (₹)</label><input id="m-l1v" type="text" inputmode="decimal" wire:model="step.l1_value" class="input tabular-nums">@error('l1_value')<p class="error">{{ $message }}</p>@enderror</div>
                        </div>
                        @if ($tender->items->isNotEmpty())
                            <fieldset>
                                <legend class="label">L1 rate per item (optional, ₹ before GST)</legend>
                                <div class="grid gap-2 sm:grid-cols-2">
                                    @foreach ($tender->items as $line)
                                        <div wire:key="ml-{{ $line->id }}">
                                            <label for="m-r{{ $line->id }}" class="text-xs text-slate-600">{{ $line->item_name }} — ours {{ $rate($line->rate) }}</label>
                                            <input id="m-r{{ $line->id }}" type="text" inputmode="decimal" wire:model="step.l1_rates.{{ $line->id }}" class="input tabular-nums">
                                            @error('l1_rates.'.$line->id)<p class="error">{{ $message }}</p>@enderror
                                        </div>
                                    @endforeach
                                </div>
                            </fieldset>
                        @endif
                    @endif

                    @if ($to === TenderStage::Won)
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div><label for="m-ref" class="label">Supply order number</label><input id="m-ref" type="text" wire:model="step.award_reference" class="input" maxlength="100">@error('award_reference')<p class="error">{{ $message }}</p>@enderror</div>
                            <div><label for="m-adate" class="label">Order date</label><input id="m-adate" type="date" wire:model="step.award_date" class="input">@error('award_date')<p class="error">{{ $message }}</p>@enderror</div>
                            <div><label for="m-aval" class="label">Order value (₹)</label><input id="m-aval" type="text" inputmode="decimal" wire:model="step.award_value" class="input tabular-nums">@error('award_value')<p class="error">{{ $message }}</p>@enderror</div>
                            <div><label for="m-dby" class="label">Deliver by</label><input id="m-dby" type="date" wire:model="step.deliver_by" class="input">@error('deliver_by')<p class="error">{{ $message }}</p>@enderror</div>
                            <div><label for="m-pbg" class="label">Performance guarantee (₹, optional)</label><input id="m-pbg" type="text" inputmode="decimal" wire:model="step.pbg_amount" class="input tabular-nums">@error('pbg_amount')<p class="error">{{ $message }}</p>@enderror</div>
                            <div><label for="m-pbgv" class="label">Guarantee valid until</label><input id="m-pbgv" type="date" wire:model="step.pbg_valid_until" class="input">@error('pbg_valid_until')<p class="error">{{ $message }}</p>@enderror</div>
                        </div>
                    @endif

                    <div>
                        <label for="m-note" class="label">{{ in_array($to, [TenderStage::NoBid, TenderStage::Cancelled, TenderStage::Lost, TenderStage::Disqualified], true) ? 'Why?' : 'Note (optional)' }}</label>
                        <textarea id="m-note" rows="2" wire:model="step.note" class="input" maxlength="500"></textarea>
                        @error('note')<p class="error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Back</button>
                    <button type="submit" class="btn-primary">Save</button>
                </div>
            </form>
        </div>
    @endif

    @if ($emdAction !== '')
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="e-title">
            <form wire:submit="saveEmd" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="e-title" class="text-sm font-semibold text-slate-900">{{ ['paid' => 'EMD paid', 'refunded' => 'EMD refunded', 'forfeited' => 'EMD forfeited', 'fee' => 'Tender fee paid'][$emdAction] }}</h2></div>
                <div class="card-body space-y-3">
                    @error('emd')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror
                    <div><label for="e-on" class="label">On</label><input id="e-on" type="date" wire:model="emd.on" class="input max-w-xs">@error('on')<p class="error">{{ $message }}</p>@enderror</div>
                    @if ($emdAction === 'paid')
                        <div><label for="e-ref" class="label">DD / bank guarantee / payment reference</label><input id="e-ref" type="text" wire:model="emd.reference" class="input" maxlength="100">@error('reference')<p class="error">{{ $message }}</p>@enderror</div>
                        @if ($tender->emd_mode === 'bg')
                            <div><label for="e-valid" class="label">Bank guarantee valid until</label><input id="e-valid" type="date" wire:model="emd.valid_until" class="input max-w-xs">@error('valid_until')<p class="error">{{ $message }}</p>@enderror</div>
                        @endif
                    @endif
                    @if ($emdAction !== 'fee')
                        <div><label for="e-note" class="label">{{ $emdAction === 'forfeited' ? 'Why?' : 'Note (optional)' }}</label><textarea id="e-note" rows="2" wire:model="emd.note" class="input" maxlength="300"></textarea>@error('note')<p class="error">{{ $message }}</p>@enderror</div>
                    @endif
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Back</button>
                    <button type="submit" class="btn-primary">Save</button>
                </div>
            </form>
        </div>
    @endif

    @if ($reopening)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 sm:p-8" role="dialog" aria-modal="true" aria-labelledby="r-title">
            <form wire:submit="confirmReopen" class="card w-full max-w-lg" novalidate>
                <div class="card-header"><h2 id="r-title" class="text-sm font-semibold text-slate-900">Re-open bid {{ $tender->tender_number }} for changes</h2></div>
                <div class="card-body">
                    <p class="mb-3 text-sm text-slate-600">The bid goes back to draft and must be approved again before it is submitted.</p>
                    <label for="r-reason" class="label">What has to change?</label>
                    <textarea id="r-reason" rows="3" wire:model="reason" class="input" maxlength="500"></textarea>
                    @error('reason')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="flex justify-end gap-3 border-t border-slate-200 px-5 py-3">
                    <button type="button" wire:click="dismiss" class="btn-secondary">Back</button>
                    <button type="submit" class="btn-primary">Re-open</button>
                </div>
            </form>
        </div>
    @endif
</div>
