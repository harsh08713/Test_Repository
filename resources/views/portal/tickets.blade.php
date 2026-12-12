@php
    use App\Modules\Portal\Services\PortalAccess;
    use App\Modules\Shared\Support\Format;
@endphp
<x-portal-layout title="Support">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold text-slate-900">Support</h1>
            <p class="mt-1 text-sm text-slate-600">Problems and questions you have raised with us, and our replies.</p>
        </div>
        <a href="{{ route('portal.tickets.create') }}" class="btn-primary">Raise a ticket</a>
    </div>

    <div class="card">
        <div class="table-wrap">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500">
                    <tr><th class="px-4 py-2">Ticket</th><th class="px-4 py-2">About</th><th class="px-4 py-2">Raised</th><th class="px-4 py-2">Status</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($tickets as $t)
                        <tr>
                            <td class="px-4 py-2"><a href="{{ route('portal.tickets.show', $t->id) }}" class="inline-flex min-h-8 items-center font-mono text-xs font-medium text-brand-700 hover:underline">{{ $t->ticket_number }}</a></td>
                            <td class="px-4 py-2">{{ $t->subject }}<span class="block text-xs text-slate-500">{{ $t->category?->name }}</span></td>
                            <td class="px-4 py-2">{{ Format::date($t->created_at) }}</td>
                            <td class="px-4 py-2">{{ PortalAccess::ticketLabel($t) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-6 text-center text-slate-500">No ticket yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($tickets->hasPages())<div class="border-t border-slate-100 px-4 py-3">{{ $tickets->links() }}</div>@endif
    </div>
</x-portal-layout>
