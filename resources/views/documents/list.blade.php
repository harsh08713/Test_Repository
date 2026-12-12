@php
    use App\Modules\Shared\Support\Format;

    $size = fn (int $bytes) => $bytes >= 1048576 ? number_format($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
@endphp
<div class="space-y-5">
    <div class="max-w-3xl">
        <h1 class="text-2xl font-semibold text-slate-900">Documents</h1>
        <p class="mt-1 text-sm text-slate-500">Drawings, certificates, agreements, delivery notes and photos kept on ledgers, items, orders, receipts, assets and the other records you can open. A document is added on its record’s page; a new file for it is a new version, and every earlier version is kept.</p>
    </div>

    <div class="card">
        <div class="card-header flex-wrap gap-2">
            <x-filters :values="[$category, $recordType, $expiry]" id="document-filters">
            <x-slot:primary>
                <label for="doc-q" class="sr-only">Search</label>
                <input id="doc-q" type="search" wire:model.live.debounce.400ms="search" class="input w-full sm:w-64" placeholder="Title or file name" autocomplete="off">
            </x-slot:primary>
            <label for="doc-kind" class="sr-only">Kind</label>
            <select id="doc-kind" wire:model.live="category" class="input w-full sm:w-52">
                <option value="">Every kind</option>
                @foreach ($categories as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            <label for="doc-on" class="sr-only">Record</label>
            <select id="doc-on" wire:model.live="recordType" class="input w-full sm:w-44">
                <option value="">On any record</option>
                @foreach ($types as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            <label for="doc-expiry" class="sr-only">Valid until</label>
            <select id="doc-expiry" wire:model.live="expiry" class="input w-full sm:w-48">
                <option value="">Any validity</option>
                @foreach ($expiries as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Document</th><th>Kind</th><th>On</th><th>Valid until</th><th>Latest version</th></tr></thead>
                <tbody>
                    @forelse ($documents as $doc)
                        @php
                            $record = $records[$doc->id] ?? null;
                            $latest = $doc->versions->first();
                            $left = $doc->daysLeft();
                        @endphp
                        @if ($record)
                            <tr wire:key="doc-{{ $doc->id }}">
                                <td>@if ($latest)<a href="{{ route('documents.download', [$doc->id, $latest->version]) }}" class="font-medium text-brand-700 hover:underline">{{ $doc->title }}</a>@else{{ $doc->title }}@endif</td>
                                <td>{{ $categories[$doc->category] ?? $doc->category }}</td>
                                <td><span class="block text-xs text-slate-500">{{ $subjects->label($doc->subject_type) }}</span>@if ($subjects->url($record))<a href="{{ $subjects->url($record) }}" wire:navigate class="text-brand-700 hover:underline">{{ $subjects->name($record) }}</a>@else{{ $subjects->name($record) }}@endif</td>
                                <td class="tabular-nums">
                                    @if ($left === null)
                                        —
                                    @else
                                        <span @class(['badge', 'bg-rose-100 text-rose-800' => $left < 0, 'bg-amber-100 text-amber-800' => $left >= 0 && $left <= $soonDays, 'bg-emerald-50 text-emerald-800' => $left > $soonDays])>{{ Format::date($doc->valid_until) }}</span>
                                        <span class="block text-xs text-slate-500">{{ $left < 0 ? 'ran out '.abs($left).' days ago' : ($left === 0 ? 'runs out today' : 'in '.$left.' days') }}</span>
                                    @endif
                                </td>
                                <td class="text-xs text-slate-600">@if ($latest)v{{ $latest->version }} · {{ $latest->name }} · {{ $size($latest->size) }}<span class="block">{{ $latest->uploader?->name ?? 'Former user' }} · {{ Format::dateTime($latest->created_at) }}</span>@endif</td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="5" class="py-10 text-center text-slate-500">No documents{{ $search !== '' || $category !== '' || $recordType !== '' || $expiry !== '' ? ' match these filters' : ' yet — add one on a record’s page' }}.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($documents->hasPages())<div class="border-t border-slate-100 px-5 py-3">{{ $documents->links() }}</div>@endif
    </div>
</div>
