@php
    use App\Modules\Shared\Support\Format;

    $size = fn (int $bytes) => $bytes >= 1048576 ? number_format($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
@endphp
<div>
    @if ($visible)
        <section class="card" aria-labelledby="docs-{{ $recordType }}-{{ $recordId }}">
            <div class="card-header">
                <h2 id="docs-{{ $recordType }}-{{ $recordId }}" class="text-sm font-semibold text-slate-900">Documents</h2>
                <div class="flex items-center gap-3">
                    <span class="text-xs text-slate-500">{{ $documents->count() }}</span>
                    @if ($canAdd && ! $adding)<button type="button" wire:click="startAdding" class="btn-secondary btn-sm">Add a document</button>@endif
                </div>
            </div>

            {{-- the panel's own notice: never the page's flash message (that is the page's to show, once) --}}
            @if ($notice !== '')<p class="mx-5 mt-3 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{{ $notice }}</p>@endif
            @error('panel')<div class="mx-5 mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

            @if ($adding)
                <form wire:submit="addDocument" class="grid gap-3 border-b border-slate-100 px-5 py-4 sm:grid-cols-2" novalidate>
                    <div class="sm:col-span-2">
                        <label for="doc-file-{{ $recordId }}" class="label">File <span class="font-normal text-slate-500">(PDF, picture, text, CSV, Word, Excel, PowerPoint — up to {{ $maxMb }} MB)</span></label>
                        <input id="doc-file-{{ $recordId }}" type="file" wire:model="upload" accept="{{ $accept }}" class="input">
                        <p wire:loading wire:target="upload" class="mt-1 text-xs text-slate-500">Uploading…</p>
                        @unless ($scanned)<p class="mt-1 text-xs text-slate-500">No virus scanner is connected: files are kept as uploaded, not scanned.</p>@endunless
                        @error('upload')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="doc-title-{{ $recordId }}" class="label">Title <span class="font-normal text-slate-500">(blank: the file’s name)</span></label>
                        <input id="doc-title-{{ $recordId }}" type="text" wire:model="title" maxlength="150" class="input">
                        @error('title')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="doc-cat-{{ $recordId }}" class="label">Kind</label>
                        <select id="doc-cat-{{ $recordId }}" wire:model="category" class="input">@foreach ($categories as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                        @error('category')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="doc-until-{{ $recordId }}" class="label">Valid until <span class="font-normal text-slate-500">(certificates, licences, agreements)</span></label>
                        <input id="doc-until-{{ $recordId }}" type="date" wire:model="validUntil" class="input">
                        @error('validUntil')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="doc-note-{{ $recordId }}" class="label">Note <span class="font-normal text-slate-500">(optional)</span></label>
                        <input id="doc-note-{{ $recordId }}" type="text" wire:model="note" maxlength="300" class="input">
                        @error('note')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div class="flex justify-end gap-2 sm:col-span-2">
                        <button type="button" wire:click="cancelAdding" class="btn-ghost">Cancel</button>
                        <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="upload,addDocument">Add the document</button>
                    </div>
                </form>
            @endif

            <ul class="divide-y divide-slate-100">
                @forelse ($documents as $doc)
                    @php
                        $latest = $doc->versions->first();
                        $left = $doc->daysLeft();
                    @endphp
                    <li class="px-5 py-3 text-sm" wire:key="doc-{{ $doc->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-medium text-slate-900">
                                    @if ($latest)<a href="{{ route('documents.download', [$doc->id, $latest->version]) }}" class="text-brand-700 hover:underline">{{ $doc->title }}</a>@else{{ $doc->title }}@endif
                                    <span class="ml-1 badge bg-slate-100 text-slate-700">{{ $categories[$doc->category] ?? $doc->category }}</span>
                                    @if ($left !== null)
                                        <span @class(['ml-1 badge', 'bg-rose-100 text-rose-800' => $left < 0, 'bg-amber-100 text-amber-800' => $left >= 0 && $left <= $soonDays, 'bg-emerald-50 text-emerald-800' => $left > $soonDays])>
                                            {{ $left < 0 ? 'Expired '.Format::date($doc->valid_until) : 'Valid until '.Format::date($doc->valid_until) }}
                                        </span>
                                    @endif
                                </p>
                                @if ($latest)
                                    <p class="mt-0.5 text-xs text-slate-500">v{{ $latest->version }} · {{ $latest->name }} · {{ $size($latest->size) }} · {{ $latest->uploader?->name ?? 'Former user' }} · {{ Format::dateTime($latest->created_at) }}@if ($latest->note) · {{ $latest->note }}@endif</p>
                                @endif
                            </div>
                            <div class="flex flex-wrap gap-x-3 gap-y-1 text-xs font-medium">
                                @if ($doc->version_count > 1)<button type="button" wire:click="toggleVersions({{ $doc->id }})" class="text-slate-600 hover:underline">{{ $showingVersions === $doc->id ? 'Hide versions' : 'All '.$doc->version_count.' versions' }}</button>@endif
                                @if ($canChange[$doc->id] ?? false)
                                    <button type="button" wire:click="startVersion({{ $doc->id }})" class="text-brand-700 hover:underline">New version</button>
                                    <button type="button" wire:click="startEditing({{ $doc->id }})" class="text-brand-700 hover:underline">Edit details</button>
                                @endif
                                @if ($canRemove[$doc->id] ?? false)<button type="button" wire:click="askToRemove({{ $doc->id }})" class="text-rose-700 hover:underline">Remove</button>@endif
                            </div>
                        </div>

                        @if ($showingVersions === $doc->id)
                            <ul class="mt-2 space-y-1 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">
                                @foreach ($doc->versions as $v)
                                    <li wire:key="docv-{{ $v->id }}"><a href="{{ route('documents.download', [$doc->id, $v->version]) }}" class="font-medium text-brand-700 hover:underline">v{{ $v->version }}</a> · {{ $v->name }} · {{ $size($v->size) }} · {{ $v->uploader?->name ?? 'Former user' }} · {{ Format::dateTime($v->created_at) }}@if ($v->note) · {{ $v->note }}@endif</li>
                                @endforeach
                            </ul>
                        @endif

                        @if ($versionOf === $doc->id)
                            <form wire:submit="addVersion" class="mt-2 grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-2" novalidate>
                                <div>
                                    <label for="docv-file-{{ $doc->id }}" class="label">The new file</label>
                                    <input id="docv-file-{{ $doc->id }}" type="file" wire:model="versionUpload" accept="{{ $accept }}" class="input">
                                    @error('versionUpload')<p class="error">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    <label for="docv-note-{{ $doc->id }}" class="label">What changed <span class="font-normal text-slate-500">(optional)</span></label>
                                    <input id="docv-note-{{ $doc->id }}" type="text" wire:model="versionNote" maxlength="300" class="input">
                                    @error('versionNote')<p class="error">{{ $message }}</p>@enderror
                                </div>
                                <div class="flex justify-end gap-2 sm:col-span-2">
                                    <button type="button" wire:click="cancelVersion" class="btn-ghost">Cancel</button>
                                    <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="versionUpload,addVersion">Add version {{ $doc->version_count + 1 }}</button>
                                </div>
                            </form>
                        @endif

                        @if ($editing === $doc->id)
                            <form wire:submit="saveDetails" class="mt-2 grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-3" novalidate>
                                <div>
                                    <label for="doce-title-{{ $doc->id }}" class="label">Title</label>
                                    <input id="doce-title-{{ $doc->id }}" type="text" wire:model="editTitle" maxlength="150" class="input">
                                    @error('editTitle')<p class="error">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    <label for="doce-cat-{{ $doc->id }}" class="label">Kind</label>
                                    <select id="doce-cat-{{ $doc->id }}" wire:model="editCategory" class="input">@foreach ($categories as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                                    @error('editCategory')<p class="error">{{ $message }}</p>@enderror
                                </div>
                                <div>
                                    <label for="doce-until-{{ $doc->id }}" class="label">Valid until</label>
                                    <input id="doce-until-{{ $doc->id }}" type="date" wire:model="editValidUntil" class="input">
                                    @error('editValidUntil')<p class="error">{{ $message }}</p>@enderror
                                </div>
                                <div class="flex justify-end gap-2 sm:col-span-3">
                                    <button type="button" wire:click="cancelEditing" class="btn-ghost">Cancel</button>
                                    <button type="submit" class="btn-primary">Save</button>
                                </div>
                            </form>
                        @endif
                    </li>
                @empty
                    <li class="px-5 py-4 text-sm text-slate-500">No documents on this record.</li>
                @endforelse
            </ul>
        </section>

        @if ($removing !== 0)
            <div class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4" role="dialog" aria-modal="true" aria-labelledby="doc-remove-{{ $recordId }}">
                <div class="card w-full max-w-lg">
                    <div class="card-header"><h2 id="doc-remove-{{ $recordId }}" class="text-sm font-semibold text-slate-900">Remove the document</h2></div>
                    <div class="card-body space-y-3 text-sm">
                        <p class="text-slate-600">It disappears from this record. Its files are kept and the removal is recorded in the record’s history.</p>
                        <div>
                            <label for="doc-reason-{{ $recordId }}" class="label">Why</label>
                            <textarea id="doc-reason-{{ $recordId }}" wire:model="removeReason" rows="2" class="input" maxlength="300"></textarea>
                            @error('removeReason')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <div class="flex justify-end gap-2 border-t border-slate-100 px-5 py-3">
                        <button type="button" wire:click="keepDocument" class="btn-ghost">Back</button>
                        <button type="button" wire:click="removeDocument" class="btn-primary">Remove it</button>
                    </div>
                </div>
            </div>
        @endif
    @endif
</div>
