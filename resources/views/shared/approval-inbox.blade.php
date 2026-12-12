<div class="space-y-5">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">Pending approvals</h1>
        <p class="mt-1 text-sm text-slate-500">Documents waiting for you to approve or reject. Rejecting needs a comment so the author knows what to fix.</p>
    </div>

    @if ($notice !== '')
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-900" aria-live="polite">{{ $notice }}</div>
    @endif

    @if ($this->imports->isNotEmpty())
        <div class="card">
            <div class="card-header"><h2 class="text-sm font-semibold text-slate-900">From spreadsheet imports</h2></div>
            <ul class="divide-y divide-slate-100">
                @foreach ($this->imports as $group)
                    <li class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" wire:key="import-{{ $group['batch']->id }}">
                        <div class="text-sm">
                            <p class="font-medium text-slate-900">{{ $group['batch']->original_filename }}</p>
                            <p class="text-slate-500">{{ number_format($group['count']) }} waiting for you · imported by {{ $group['batch']->uploader?->name ?? '—' }}. Each is still approved on its own, with every check; open any row below to look first.</p>
                        </div>
                        <button type="button" wire:click="approveImport({{ $group['batch']->id }})" wire:confirm="Approve all {{ $group['count'] }} from this import?" class="btn-primary btn-sm" wire:loading.attr="disabled">Approve all {{ number_format($group['count']) }}</button>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @error('inbox')
        <div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>
    @enderror

    <div class="card">
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Document</th><th>Type</th><th>Level</th><th>Submitted by</th><th>Submitted</th><th class="text-right">Action</th></tr></thead>
                <tbody>
                    @forelse ($this->items as $approval)
                        <tr wire:key="approval-{{ $approval->id }}">
                            <td class="font-medium text-slate-900">
                                @if ($url = $approval->approvable->approvalUrl())
                                    <a href="{{ $url }}" class="text-brand-600 hover:underline">{{ $approval->approvable->approvalTitle() }}</a>
                                @else
                                    {{ $approval->approvable->approvalTitle() }}
                                @endif
                            </td>
                            <td>{{ $approval->document_type->label() }}</td>
                            <td>{{ $approval->level }}@if ($approval->level_name) · {{ $approval->level_name }}@endif</td>
                            <td>{{ $approval->submitter?->name ?? '—' }}</td>
                            <td class="whitespace-nowrap">{{ \App\Modules\Shared\Support\Format::dateTime($approval->created_at) }}</td>
                            <td class="text-right">
                                @if ($deciding === $approval->id)
                                    <div class="ml-auto w-64 space-y-2 text-left">
                                        <textarea wire:model="comment" rows="2" class="input" placeholder="Reason for rejecting…" aria-label="Rejection reason"></textarea>
                                        @error('comment') <p class="error">{{ $message }}</p> @enderror
                                        <div class="flex justify-end gap-2">
                                            <button type="button" wire:click="$set('deciding', null)" class="btn-ghost btn-sm">Cancel</button>
                                            <button type="button" wire:click="reject" class="btn-danger btn-sm">Confirm reject</button>
                                        </div>
                                    </div>
                                @else
                                    <div class="flex justify-end gap-2">
                                        <button type="button" wire:click="approve({{ $approval->id }})" class="btn-primary btn-sm">Approve</button>
                                        <button type="button" wire:click="startReject({{ $approval->id }})" class="btn-secondary btn-sm">Reject</button>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-12 text-center text-slate-500">Nothing is waiting for you.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
