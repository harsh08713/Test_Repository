@php
    use App\Modules\Portal\Services\PortalAccess;
    use App\Modules\Shared\Support\Format;
@endphp
<x-portal-layout :title="'Ticket '.$t->ticket_number">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('portal.tickets.index') }}" class="hover:text-brand-700">Support</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $t->subject }}</h1>
        <p class="mt-1 text-sm text-slate-600"><span class="font-mono text-xs">{{ $t->ticket_number }}</span> · {{ $t->category?->name }} · raised {{ Format::dateTime($t->created_at) }} · <strong>{{ PortalAccess::ticketLabel($t) }}</strong></p>
    </div>

    <section class="card" aria-labelledby="t-desc">
        <div class="card-header"><h2 id="t-desc" class="text-sm font-semibold text-slate-900">What was reported</h2></div>
        <p class="card-body whitespace-pre-line break-words text-sm text-slate-800">{{ $t->description }}</p>
    </section>

    @if ($t->state === 'resolved' || $t->state === 'closed')
        <section class="card" aria-labelledby="t-res">
            <div class="card-header"><h2 id="t-res" class="text-sm font-semibold text-slate-900">How it was resolved</h2><span class="text-xs text-slate-500">{{ Format::dateTime($t->resolved_at) }}</span></div>
            <p class="card-body whitespace-pre-line break-words text-sm text-slate-800">{{ $t->resolution }}</p>
        </section>
    @endif

    <section class="card" aria-labelledby="t-talk">
        <div class="card-header"><h2 id="t-talk" class="text-sm font-semibold text-slate-900">Conversation</h2></div>
        <div class="card-body space-y-4">
            <ul class="space-y-3">
                @forelse ($notes as $note)
                    <li @class(['rounded-lg px-3 py-2 text-sm', 'border border-emerald-200 bg-emerald-50' => $note->portal_user_id !== null, 'border border-sky-200 bg-sky-50' => $note->portal_user_id === null])>
                        <p class="text-xs text-slate-600"><span class="font-medium text-slate-800">{{ $note->portal_user_id !== null ? ($note->portalUser?->name ?? 'You') : 'Support team' }}</span> · {{ Format::dateTime($note->created_at) }}</p>
                        <p class="mt-1 whitespace-pre-line break-words text-slate-900">{{ $note->body }}</p>
                    </li>
                @empty
                    <li class="text-sm text-slate-500">No replies yet. We will answer here.</li>
                @endforelse
            </ul>

            @if ($open)
                <form method="POST" action="{{ route('portal.tickets.reply', $t->id) }}" class="space-y-2" novalidate>
                    @csrf
                    <label for="t-body" class="label">Add a message</label>
                    <textarea id="t-body" name="body" rows="3" maxlength="5000" class="input" required>{{ old('body') }}</textarea>
                    @error('body')<p class="error" role="alert">{{ $message }}</p>@enderror
                    <div class="flex justify-end"><button type="submit" class="btn-primary">Send</button></div>
                </form>
            @else
                <p class="text-sm text-slate-600">This ticket is {{ strtolower(PortalAccess::ticketLabel($t)) }}. If the problem is back, please <a href="{{ route('portal.tickets.create') }}" class="text-brand-700 underline">raise a new ticket</a>.</p>
            @endif
        </div>
    </section>
</x-portal-layout>
