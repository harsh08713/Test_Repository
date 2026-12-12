<div class="space-y-5">
    <div class="max-w-3xl">
        <h1 class="text-2xl font-semibold text-slate-900">Labels</h1>
        <p class="mt-1 text-sm text-slate-500">Print labels with a barcode (Code 128) and a QR code for items or for batches that have stock. An item’s label carries its code; a batch’s label carries <span class="font-mono">CODE|BATCH</span>, which the <em>Scan</em> page reads back. An item with no code has nothing to print and is left out. Printing changes nothing.</p>
    </div>

    <div class="card">
        <div class="card-body space-y-4">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="lb-kind" class="label">Labels for</label>
                    <select id="lb-kind" wire:model.live="kind" class="input">
                        @if ($canItems)<option value="item">Items</option>@endif
                        @if ($canBatches)<option value="batch">Batches with stock</option>@endif
                    </select>
                </div>
                <div>
                    <label for="lb-search" class="label">Search</label>
                    <input id="lb-search" type="search" wire:model.live.debounce.400ms="search" class="input" placeholder="{{ $kind === 'batch' ? 'Item, code or batch' : 'Name or code' }}" autocomplete="off">
                </div>
                <div>
                    <label for="lb-layout" class="label">Layout</label>
                    <select id="lb-layout" wire:model.live="layout" class="input">
                        @foreach ($layouts as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label for="lb-copies" class="label">Copies of each</label>
                    <input id="lb-copies" type="number" min="1" max="50" wire:model.live.debounce.400ms="copies" class="input">
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if ($printUrl)
                    <a href="{{ $printUrl }}" target="_blank" rel="noopener" class="btn-primary">Print or preview {{ $chosen }} chosen</a>
                    <a href="{{ $pdfUrl }}" class="btn-secondary">Download PDF</a>
                    <button type="button" wire:click="selectNone" class="btn-ghost">Clear the choice</button>
                @else
                    <span class="text-sm text-slate-500">Tick the {{ $kind === 'batch' ? 'batches' : 'items' }} to print, then print or download.</span>
                @endif
                <span class="ml-auto text-xs text-slate-500">At most {{ $max }} labels in one print.</span>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    @if ($kind === 'batch')
                        <tr><th class="w-10"><span class="sr-only">Choose</span></th><th>Item</th><th>Batch</th><th>Expiry</th><th>Label reads</th></tr>
                    @else
                        <tr><th class="w-10"><span class="sr-only">Choose</span></th><th>Item</th><th>Code</th><th>Unit</th></tr>
                    @endif
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        @if ($kind === 'batch')
                            <tr wire:key="lb-b-{{ $row->id }}">
                                <td><input type="checkbox" wire:model.live="selected" value="{{ $row->id }}" id="lb-{{ $row->id }}" aria-label="Choose batch {{ $row->batch_no }}"></td>
                                <td><span class="font-medium text-slate-900">{{ $row->item?->name }}</span></td>
                                <td class="font-mono text-xs">{{ $row->batch_no }}</td>
                                <td class="tabular-nums">{{ $row->expiry_date ? $row->expiry_date->format('d-m-Y') : '—' }}</td>
                                <td class="font-mono text-xs text-slate-600">{{ $row->item?->code ? $row->item->code.'|'.$row->batch_no : 'no item code' }}</td>
                            </tr>
                        @else
                            <tr wire:key="lb-i-{{ $row->id }}">
                                <td><input type="checkbox" wire:model.live="selected" value="{{ $row->id }}" id="lb-{{ $row->id }}" aria-label="Choose {{ $row->name }}"></td>
                                <td><span class="font-medium text-slate-900">{{ $row->name }}</span></td>
                                <td class="font-mono text-xs">{{ $row->code ?: '—' }}@if (! $row->code) <span class="font-sans text-amber-700">no code yet</span>@endif</td>
                                <td>{{ $row->baseUnit?->code }}</td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="5" class="py-10 text-center text-slate-500">{{ $kind === 'batch' ? 'No batch with stock matches.' : 'No item matches.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if (count($rows) >= $limit)<p class="border-t border-slate-100 px-5 py-3 text-xs text-slate-500">Showing the first {{ $limit }}: narrow the search to find others.</p>@endif
    </div>
</div>
