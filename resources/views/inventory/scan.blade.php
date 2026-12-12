@php
    $qty = fn ($v) => rtrim(rtrim((string) $v, '0'), '.') ?: '0';
    $statuses = ['active' => ['Usable', 'bg-emerald-100 text-emerald-800'], 'quarantine' => ['On hold', 'bg-amber-100 text-amber-800'], 'expired' => ['Expired', 'bg-rose-100 text-rose-800']];
@endphp
<div class="mx-auto max-w-3xl space-y-5"
     x-data="{
        supported: 'BarcodeDetector' in window && !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia),
        open: false, stream: null, timer: null, problem: '',
        stop() {
            clearInterval(this.timer); this.timer = null;
            if (this.stream) { this.stream.getTracks().forEach((t) => t.stop()); this.stream = null; }
            this.open = false;
        },
        async start() {
            this.problem = '';
            try {
                this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
                this.open = true;
                await this.$nextTick();
                const video = this.$refs.video;
                video.srcObject = this.stream;
                await video.play();
                const detector = new BarcodeDetector({ formats: ['code_128', 'qr_code', 'code_39', 'ean_13', 'ean_8', 'upc_a'] });
                this.timer = setInterval(async () => {
                    try {
                        const hits = await detector.detect(video);
                        if (hits.length > 0) { const value = hits[0].rawValue; this.stop(); $wire.code = value; $wire.lookup(); }
                    } catch (e) { /* a frame that cannot be read: try the next */ }
                }, 300);
            } catch (e) {
                this.stop();
                this.problem = 'The camera could not be opened. It needs your permission and a secure (https) address.';
            }
        },
     }"
     x-on:beforeunload.window="stop()">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">Scan</h1>
        <p class="mt-1 text-sm text-slate-500">Scan a barcode or QR code, or type a code, to see the item or batch and what is on hand at your branches. A barcode scanner types the code and presses Enter. Items are found by their code or by any alias (a supplier’s own barcode registered on the item); a batch label reads <span class="font-mono">CODE|BATCH</span>.</p>
    </div>

    <div class="card">
        <div class="card-body space-y-3">
            <form wire:submit="lookup" class="flex flex-wrap items-end gap-2">
                <div class="min-w-0 flex-1">
                    <label for="scan-code" class="label">Code</label>
                    <input id="scan-code" type="text" wire:model="code" autofocus autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="100" class="input font-mono" placeholder="ITM-00001 or ITM-00001|B-17">
                </div>
                <button type="submit" class="btn-primary">Look up</button>
                <button type="button" x-show="supported" x-cloak x-on:click="start()" class="btn-secondary">Use camera</button>
                @if ($searched)<button type="button" wire:click="clear" class="btn-ghost">Clear</button>@endif
            </form>
            <p x-show="problem" x-cloak x-text="problem" class="text-sm text-rose-700" role="alert"></p>
            <div x-show="open" x-cloak class="space-y-2">
                <video x-ref="video" playsinline muted class="w-full max-w-md rounded-lg bg-black"></video>
                <button type="button" x-on:click="stop()" class="btn-ghost">Stop the camera</button>
            </div>
        </div>
    </div>

    @if ($searched && $found === null)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" role="alert">Nothing answers to “{{ $code }}”. Check the code, or the item may not have one yet (an item gets its code on its Inventory stage).</div>
    @endif

    @if ($found)
        @php $item = $found['item']; $batch = $found['batch']; @endphp
        <section class="card" aria-labelledby="scan-item">
            <div class="card-header">
                <div class="min-w-0">
                    <h2 id="scan-item" class="text-lg font-semibold text-slate-900">{{ $item->name }}</h2>
                    <p class="text-sm text-slate-500"><span class="font-mono">{{ $item->code }}</span> · {{ $item->baseUnit?->name ?? $item->baseUnit?->code }}@if ($item->tracking === 'batch') · tracked by batch @endif</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    @if ($canOpenItem)<a href="{{ route('masters.items.show', $item) }}" wire:navigate class="btn-secondary btn-sm">Open item</a>@endif
                    @if ($canLabel)<a href="{{ route('inventory.labels.print', $batch ? ['kind' => 'batch', 'ids' => $batch->id] : ['kind' => 'item', 'ids' => $item->id]) }}" target="_blank" rel="noopener" class="btn-secondary btn-sm">Print label</a>@endif
                </div>
            </div>
            <div class="card-body space-y-3 text-sm">
                @if ($found['note'])<p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800" role="alert">{{ $found['note'] }}</p>@endif
                @if ($batch)
                    <dl class="grid gap-3 sm:grid-cols-4">
                        <div><dt class="text-xs text-slate-500">Batch</dt><dd class="font-mono text-slate-900">{{ $batch->batch_no }}</dd></div>
                        <div><dt class="text-xs text-slate-500">Lot</dt><dd class="text-slate-900">{{ $batch->lot_no ?: '—' }}</dd></div>
                        <div><dt class="text-xs text-slate-500">Expiry</dt><dd class="tabular-nums text-slate-900">{{ $batch->expiry_date ? $batch->expiry_date->format('d-m-Y') : '—' }}</dd></div>
                        <div><dt class="text-xs text-slate-500">Status</dt><dd><span class="badge {{ ($statuses[$batch->status] ?? $statuses['active'])[1] }}">{{ ($statuses[$batch->status] ?? $statuses['active'])[0] }}</span></dd></div>
                    </dl>
                @endif
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>Branch</th>@if (! $batch)<th>Batch</th>@endif<th class="text-right">On hand</th></tr></thead>
                        <tbody>
                            @forelse ($stock as $row)
                                <tr wire:key="sc-{{ $row->id }}">
                                    <td>{{ $row->location?->name }}</td>
                                    @if (! $batch)<td>@if ($row->batch)<span class="font-mono text-xs">{{ $row->batch->batch_no }}</span>@if ($row->batch->expiry_date) <span class="text-xs text-slate-500">exp {{ $row->batch->expiry_date->format('d-m-Y') }}</span>@endif @else — @endif</td>@endif
                                    <td class="text-right tabular-nums">{{ $qty($row->quantity) }} {{ $item->baseUnit?->code }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="{{ $batch ? 2 : 3 }}" class="py-6 text-center text-slate-500">None on hand at your branches.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    @endif
</div>
