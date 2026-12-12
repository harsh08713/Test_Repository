@php
    use App\Modules\Shared\Support\Format;
    $qty = fn ($v) => $v === null ? '' : (rtrim(rtrim((string) $v, '0'), '.') ?: '0');
    $signed = fn ($v) => $v === null ? '' : (bccomp((string) $v, '0', 3) > 0 ? '+' : '').$qty($v);
    $review = $count->stage === 'review';
@endphp
<div class="mx-auto max-w-6xl space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-slate-500"><a href="{{ route('inventory.counts.index') }}" wire:navigate class="hover:text-brand-700">Stock counts</a> › {{ $count->location?->name }}</p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">Stock count <span class="font-mono text-base font-normal text-slate-500">{{ $count->count_number }}</span></h1>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm">
                <span class="badge {{ $count->standingBadge() }}">{{ $count->standingLabel() }}</span>
                @if (! $count->isCancelled() && $count->approval_status->value !== 'draft')<span class="badge {{ $count->approval_status->badge() }}">{{ $count->approval_status->label() }}</span>@endif
                @if ($count->blind)<span class="badge bg-slate-100 text-slate-700">Blind count</span>@endif
                <span class="tabular-nums text-slate-600">{{ $count->count_date->format('d-m-Y') }}</span>
                <span class="text-slate-600">{{ $count->coverageLabel() }}@if ($count->itemGroup): {{ $count->itemGroup->name }}@endif @if ($count->scope === 'cycle') ({{ $count->cycle_days }} days) @endif</span>
                <span class="text-slate-500">Books as at {{ $count->snapshot_at->format('d-m-Y H:i') }}</span>
            </div>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('inventory.counts.sheet', $count) }}" class="btn-secondary">Count sheet (PDF)</a>
            @if ($canCount && ! $review)<button type="button" wire:click="finishCounting" wire:loading.attr="disabled" class="btn-primary">Finish counting</button>@endif
            @if ($canCount && $review)<button type="button" wire:click="backToCounting" wire:loading.attr="disabled" class="btn-secondary">Back to counting</button>@endif
            @if ($canPost)<button type="button" wire:click="postNow" wire:loading.attr="disabled" class="btn-secondary">Post the difference now</button>@endif
        </div>
    </div>

    <x-status />
    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror
    @if ($count->isCancelled())
        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">Cancelled {{ $count->cancelled_at?->format('d-m-Y H:i') }}: {{ $count->cancel_reason }}. Nothing was posted.</div>
    @endif
    @if ($count->isApproved() && $count->posted_at === null && $count->post_error)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">Approved, but the difference could not be posted yet: {{ $count->post_error }}. It is tried again automatically.</div>
    @endif
    @if ($moved > 0)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">Stock of {{ number_format($moved) }} {{ $moved === 1 ? 'line' : 'lines' }} moved after its book figure was taken. The count compares what was found with the books <em>at that moment</em>; check those lines were counted before the stock moved.</div>
    @endif

    <section class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6" aria-label="Figures">
        <div class="card px-4 py-3"><p class="text-xs text-slate-500">Lines</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">{{ number_format($summary['lines']) }}</p></div>
        <div class="card px-4 py-3"><p class="text-xs text-slate-500">Counted</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">{{ number_format($summary['counted']) }}<span class="text-sm font-normal text-slate-500"> / {{ number_format($summary['lines']) }}</span></p></div>
        @if ($hidden)
            <div class="card px-4 py-3 sm:col-span-1 lg:col-span-4"><p class="text-xs text-slate-500">Differences</p><p class="mt-1 text-sm text-slate-600">A blind count: what the books say is shown when counting is finished.</p></div>
        @else
            <div class="card px-4 py-3"><p class="text-xs text-slate-500">With a difference</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">{{ number_format($summary['differing']) }}</p></div>
            <div class="card px-4 py-3"><p class="text-xs text-slate-500">Short (estimate)</p><p class="mt-1 text-xl font-semibold tabular-nums text-rose-700">{{ Format::inr($summary['shortage_value']) }}</p></div>
            <div class="card px-4 py-3"><p class="text-xs text-slate-500">Found over (estimate)</p><p class="mt-1 text-xl font-semibold tabular-nums text-emerald-700">{{ Format::inr($summary['excess_value']) }}</p></div>
            <div class="card px-4 py-3"><p class="text-xs text-slate-500">Lines that matched</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">{{ $summary['accuracy'] === null ? '—' : $summary['accuracy'].' %' }}</p></div>
        @endif
    </section>
    @if (! $hidden)
        <p class="-mt-2 text-xs text-slate-500">Values are estimates at each line's cost when its book figure was taken. A shortage is posted at the stock's average cost on the day it is posted, which can differ.
            @if ($summary['uncosted'] > 0)<strong class="text-rose-700">{{ number_format($summary['uncosted']) }} {{ $summary['uncosted'] === 1 ? 'line has' : 'lines have' }} a difference but no cost.</strong>@endif</p>
    @endif
    @if ($posted)
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-900">Posted {{ $count->posted_at->format('d-m-Y H:i') }}: {{ number_format($posted['movements']) }} stock {{ $posted['movements'] === 1 ? 'entry' : 'entries' }}, {{ Format::inr($posted['lost_value']) }} written off as lost and {{ Format::inr($posted['found_value']) }} brought in as found, at the stock ledger's costs.
            <a href="{{ route('inventory.movements') }}" wire:navigate class="font-medium underline">Stock ledger</a></div>
    @endif

    @if ($canCount && ! $review)
        <section class="card" aria-labelledby="s-scan">
            <div class="card-header"><h2 id="s-scan" class="text-sm font-semibold text-slate-900">Scan or find</h2></div>
            <div class="card-body grid gap-4 lg:grid-cols-2">
                <form wire:submit="scanned" class="space-y-2">
                    <label for="sc-scan" class="label">Scan a label (or type a code, or CODE|BATCH)</label>
                    <div class="flex gap-2">
                        <input id="sc-scan" type="text" wire:model="scan" class="input" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="100" placeholder="ITM-0001|B-17">
                        <button type="submit" class="btn-secondary shrink-0">Find</button>
                    </div>
                    @if ($scanNote !== '')<p class="help" aria-live="polite">{{ $scanNote }}</p>@endif
                </form>

                <div class="space-y-2">
                    <p class="label">Found something that is not on the list?</p>
                    @if ($addItem)
                        <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                            <span class="truncate text-slate-900">{{ trim($addItem->code.' · '.$addItem->name) }}</span>
                            <button type="button" wire:click="clearAdd" class="shrink-0 text-xs text-brand-700 hover:underline">Change</button>
                        </div>
                        <div class="grid gap-2 sm:grid-cols-2">
                            @if ($addItem->tracking === 'batch')
                                <div>
                                    <label for="sc-add-batch" class="sr-only">Batch</label>
                                    <select id="sc-add-batch" wire:model="addBatchId" class="input">
                                        <option value="">Batch…</option>
                                        @foreach ($addBatches as $b)<option value="{{ $b->id }}">{{ $b->batch_no }}{{ $b->expiry_date ? ' · exp '.$b->expiry_date->format('d-m-Y') : '' }}</option>@endforeach
                                    </select>
                                </div>
                            @endif
                            <div>
                                <label for="sc-add-cost" class="sr-only">Cost per {{ $addItem->baseUnit?->code ?? 'unit' }}</label>
                                <input id="sc-add-cost" type="text" inputmode="decimal" wire:model="addCost" class="input tabular-nums" placeholder="Cost per {{ $addItem->baseUnit?->code ?? 'unit' }} (₹), if asked">
                            </div>
                        </div>
                        <button type="button" wire:click="addFound" wire:loading.attr="disabled" class="btn-primary btn-sm">Add to the count</button>
                    @else
                        <label for="sc-add" class="sr-only">Find the item</label>
                        <input id="sc-add" type="search" wire:model.live.debounce.300ms="addSearch" class="input" autocomplete="off" placeholder="Code, name or HSN…">
                        @if ($addResults->isNotEmpty())
                            <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                @foreach ($addResults as $hit)
                                    <li><button type="button" wire:click="pickItem({{ $hit->id }})" class="block w-full px-3 py-2 text-left hover:bg-slate-50">{{ trim($hit->code.' · '.$hit->name) }}</button></li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                    @error('add')<p class="error" role="alert">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>
    @endif

    <section class="card" aria-labelledby="s-lines">
        <div class="card-header flex-wrap">
            <h2 id="s-lines" class="text-sm font-semibold text-slate-900">Lines</h2>
            <div class="flex flex-1 flex-wrap items-center justify-end gap-3">
                <label for="sc-q" class="sr-only">Search the lines</label>
                <input id="sc-q" type="search" wire:model.live.debounce.300ms="search" placeholder="Item, code or batch…" class="input max-w-xs">
                <label for="sc-filter" class="sr-only">Show</label>
                <select id="sc-filter" wire:model.live="filter" class="input w-56">
                    @foreach (\App\Modules\Inventory\Http\Livewire\StockCountShow::FILTERS as $key => $label)
                        @if (! $hidden || ! in_array($key, ['differing', 'recount'], true))<option value="{{ $key }}">{{ $label }}{{ $key === 'recount' ? ' (over '.$percent.' %)' : '' }}</option>@endif
                    @endforeach
                </select>
            </div>
        </div>
        @if ($canCount && ! $review)
            <p class="border-b border-slate-100 px-5 py-2 text-xs text-slate-500">Type what you find in the item's base unit and press Enter to go to the next line. Record 0 for anything that is not there.</p>
        @endif
        <div class="table-wrap" x-data="{ next(el) { const all = [...document.querySelectorAll('[data-count-input]')]; const n = all[all.indexOf(el) + 1]; n ? n.focus() : el.blur(); } }"
             x-on:count-line-found.window="$nextTick(() => setTimeout(() => document.getElementById('cq-' + $event.detail.id)?.focus(), 60))">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Item</th><th>Batch</th>
                        @unless ($hidden)<th class="text-right">Books</th>@endunless
                        <th class="text-right">Counted</th>
                        @unless ($hidden)<th class="text-right">Difference</th><th class="text-right">Value (₹)</th>@endunless
                        <th>Counted by</th><th><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($lines as $line)
                        @php $differs = $line->difference !== null && bccomp((string) $line->difference, '0', 3) !== 0; @endphp
                        <tr wire:key="cl-{{ $line->id }}" @class(['bg-amber-50/60' => in_array($line->id, $flagged, true)])>
                            <td>
                                <span class="font-medium text-slate-900">{{ $line->item_name }}</span>
                                <span class="block font-mono text-xs text-slate-500">{{ $line->item_code }}</span>
                                @if ($line->added)<span class="badge bg-sky-100 text-sky-800">Added</span>@endif
                                @if (in_array($line->id, $flagged, true))<span class="badge bg-amber-100 text-amber-900">Check again</span>@endif
                            </td>
                            <td class="font-mono text-xs">{{ $line->batch_no }}</td>
                            @unless ($hidden)<td class="text-right tabular-nums">{{ $qty($line->book_quantity) }}</td>@endunless
                            <td class="text-right tabular-nums">
                                @if ($canCount && ! $review)
                                    <label for="cq-{{ $line->id }}" class="sr-only">Counted quantity of {{ $line->item_name }} {{ $line->batch_no }}</label>
                                    <span class="inline-flex items-center gap-1">
                                        <input id="cq-{{ $line->id }}" data-count-input type="text" inputmode="decimal" autocomplete="off" value="{{ $qty($line->counted_quantity) }}"
                                               wire:change="record({{ $line->id }}, $event.target.value)" x-on:keydown.enter.prevent="next($el)"
                                               class="input w-28 text-right tabular-nums @if ($line->counted_quantity !== null) border-emerald-300 @endif">
                                        <span class="text-xs text-slate-500">{{ $line->unit_code }}</span>
                                    </span>
                                    @error('line-'.$line->id)<p class="error text-left" role="alert">{{ $message }}</p>@enderror
                                @else
                                    {{ $line->counted_quantity === null ? '—' : $qty($line->counted_quantity).' '.$line->unit_code }}
                                    @if ($line->first_counted_quantity !== null)<span class="block text-xs text-slate-500" title="{{ $line->recount_note }}">first count {{ $qty($line->first_counted_quantity) }} · {{ $line->recount_note }}</span>@endif
                                @endif
                            </td>
                            @unless ($hidden)
                                <td @class(['text-right tabular-nums', 'font-medium text-rose-700' => $differs && bccomp((string) $line->difference, '0', 3) < 0, 'font-medium text-emerald-700' => $differs && bccomp((string) $line->difference, '0', 3) > 0])>{{ $line->difference === null ? '' : ($differs ? $signed($line->difference) : '0') }}</td>
                                <td class="text-right tabular-nums">{{ $line->variance_value === null ? ($differs ? 'no cost' : '') : Format::number($line->variance_value, 2) }}</td>
                            @endunless
                            <td class="text-xs text-slate-600">{{ $line->counter?->name }}@if ($line->counted_at)<span class="block tabular-nums text-slate-400">{{ $line->counted_at->format('d-m H:i') }}</span>@endif</td>
                            <td class="text-right">
                                @if ($canCount && $review)<button type="button" wire:click="startRecount({{ $line->id }})" class="btn-ghost btn-sm">Count again</button>@endif
                                @if ($canCount && ! $review && $line->added && $line->counted_quantity === null)<button type="button" wire:click="removeLine({{ $line->id }})" wire:confirm="Take this line off the count?" class="btn-ghost btn-sm">Remove</button>@endif
                            </td>
                        </tr>
                        @if ($recountLine && $recountLine->id === $line->id)
                            <tr wire:key="rc-{{ $line->id }}">
                                <td colspan="{{ $hidden ? 5 : 8 }}" class="bg-slate-50">
                                    <form wire:submit="saveRecount" class="flex flex-wrap items-end gap-3">
                                        <div>
                                            <label for="rc-qty" class="label">Counted again ({{ $line->unit_code }})</label>
                                            <input id="rc-qty" type="text" inputmode="decimal" wire:model="recountQuantity" class="input w-32 tabular-nums" autocomplete="off">
                                        </div>
                                        <div class="min-w-64 flex-1">
                                            <label for="rc-note" class="label">Why it was counted again</label>
                                            <input id="rc-note" type="text" wire:model="recountNote" class="input" maxlength="500" placeholder="e.g. second rack found behind the door">
                                        </div>
                                        <button type="submit" class="btn-primary btn-sm">Save</button>
                                        <button type="button" wire:click="stopRecount" class="btn-ghost btn-sm">Never mind</button>
                                    </form>
                                    @error('recount')<p class="error" role="alert">{{ $message }}</p>@enderror
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="{{ $hidden ? 5 : 8 }}" class="py-10 text-center text-slate-500">{{ $summary['lines'] === 0 ? 'Nothing on this count yet: scan or find what you count, and add it.' : 'No line matches.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($lines->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $lines->links() }}</div>@endif
    </section>

    <livewire:shared.approval-panel type="stock_count" :id="$count->id" :key="'ap-'.$count->id" />
    <livewire:documents.panel type="stock_count" :id="$count->id" :key="'docs-'.$count->id" />

    @if ($canCount)
        <section class="card" aria-labelledby="s-cancel">
            <details class="group">
                <summary class="cursor-pointer px-5 py-3 text-sm font-semibold text-slate-900" id="s-cancel">Cancel this count</summary>
                <form wire:submit="cancelCount" wire:confirm="Cancel this count?" class="space-y-2 border-t border-slate-100 px-5 py-4">
                    <p class="text-sm text-slate-600">Nothing is posted; the lines stay on record and their stock can be counted again on another count.</p>
                    <label for="sc-cancel" class="label">Reason</label>
                    <input id="sc-cancel" type="text" wire:model="cancelReason" class="input" maxlength="500">
                    @error('cancel')<p class="error" role="alert">{{ $message }}</p>@enderror
                    <button type="submit" class="btn-danger btn-sm">Cancel the count</button>
                </form>
            </details>
        </section>
    @endif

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
</div>
