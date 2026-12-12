@php
    use App\Modules\Shared\Support\Format;

    $badges = ['open' => 'bg-sky-100 text-sky-800', 'in_progress' => 'bg-amber-100 text-amber-800', 'waiting_customer' => 'bg-violet-100 text-violet-800', 'resolved' => 'bg-emerald-100 text-emerald-800',
        'closed' => 'bg-slate-100 text-slate-600', 'cancelled' => 'bg-slate-100 text-slate-500'];
    $urgency = ['urgent' => 'text-rose-700 font-semibold', 'high' => 'text-amber-700 font-medium', 'normal' => 'text-slate-700', 'low' => 'text-slate-500'];
@endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Support tickets</h1>
            <p class="mt-1 text-sm text-slate-500">What customers have reported — complaints, installations, warranty claims — and where each stands. A ticket nobody has taken waits in the queue; the urgent and the oldest come first.</p>
        </div>
        @if ($canCreate)<a href="{{ route('support.tickets.create') }}" wire:navigate class="btn-primary">New ticket</a>@endif
    </div>

    <x-status />

    <div class="card">
        <div class="card-header flex-wrap gap-2">
            <x-filters :values="[$show === 'all' ? '' : $show, $state === 'live' ? '' : $state, $priority, $category, $branch]" id="ticket-filters">
            <x-slot:primary>
                <label for="tk-q" class="sr-only">Search</label>
                <input id="tk-q" type="search" wire:model.live.debounce.400ms="search" class="input w-full sm:w-56" placeholder="Number, customer or subject" autocomplete="off">
            </x-slot:primary>
            <label for="tk-show" class="sr-only">Whose</label>
            <select id="tk-show" wire:model.live="show" class="input w-full sm:w-36">@foreach ($shows as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            <label for="tk-state" class="sr-only">State</label>
            <select id="tk-state" wire:model.live="state" class="input w-full sm:w-48">
                <option value="live">Still being dealt with</option>
                <option value="any">Every state</option>
                @foreach ($states as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            <label for="tk-priority" class="sr-only">Priority</label>
            <select id="tk-priority" wire:model.live="priority" class="input w-full sm:w-36"><option value="">Any priority</option>@foreach ($priorities as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            <label for="tk-cat" class="sr-only">Category</label>
            <select id="tk-cat" wire:model.live="category" class="input w-full sm:w-44"><option value="">Any category</option>@foreach ($categories as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
            <label for="tk-branch" class="sr-only">Branch</label>
            <select id="tk-branch" wire:model.live="branch" class="input w-full sm:w-44"><option value="">All my branches</option>@foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead><tr><th>Ticket</th><th>Customer</th><th>Subject</th><th>Category</th><th>Priority</th><th>With</th><th>State</th></tr></thead>
                <tbody>
                    @forelse ($tickets as $t)
                        <tr wire:key="tk-{{ $t->id }}">
                            <td><a href="{{ route('support.tickets.show', $t) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $t->ticket_number }}</a><span class="block text-xs text-slate-500">{{ Format::dateTime($t->created_at) }} · {{ $t->location?->name }}</span></td>
                            <td>{{ $t->party_name }}</td>
                            <td class="max-w-xs truncate" title="{{ $t->subject }}">{{ $t->subject }}</td>
                            <td>{{ $t->category?->name }}</td>
                            <td class="{{ $urgency[$t->priority] ?? '' }}">{{ $priorities[$t->priority] ?? $t->priority }}</td>
                            <td>{{ $t->owner?->name ?? 'Nobody yet' }}</td>
                            <td><span class="badge {{ $badges[$t->state] ?? '' }}">{{ $states[$t->state] ?? $t->state }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-10 text-center text-slate-500">No tickets{{ $search !== '' || $show !== 'all' || $state !== 'live' || $priority !== '' || $category !== '' || $branch !== '' ? ' match these filters' : ' are being dealt with' }}.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($tickets->hasPages())<div class="border-t border-slate-100 px-5 py-3">{{ $tickets->links() }}</div>@endif
    </div>
</div>
