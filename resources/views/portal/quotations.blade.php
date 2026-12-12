@php
    use App\Modules\Portal\Services\PortalAccess;
    use App\Modules\Shared\Support\Format;
@endphp
<x-portal-layout title="Quotations">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">Quotations</h1>
        <p class="mt-1 text-sm text-slate-600">Every quotation we have sent you, newest first. A changed offer is a new revision; the earlier one says it was replaced.</p>
    </div>

    <div class="card">
        <div class="table-wrap">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase text-slate-500">
                    <tr><th class="px-4 py-2">Quotation</th><th class="px-4 py-2">Sent</th><th class="px-4 py-2">Valid until</th><th class="px-4 py-2 text-right">Total</th><th class="px-4 py-2">Status</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($quotations as $q)
                        <tr>
                            <td class="px-4 py-2"><a href="{{ route('portal.quotations.show', $q->id) }}" class="inline-flex min-h-8 items-center font-medium text-brand-700 hover:underline">{{ $q->displayNumber() }}</a></td>
                            <td class="px-4 py-2">{{ Format::date($q->sent_at) }}</td>
                            <td class="px-4 py-2">{{ Format::date($q->valid_until) }}</td>
                            <td class="px-4 py-2 text-right">{{ Format::inr($q->grand_total) }}</td>
                            <td class="px-4 py-2">{{ PortalAccess::quotationLabel($q) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-6 text-center text-slate-500">No quotation has been sent to you yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($quotations->hasPages())<div class="border-t border-slate-100 px-4 py-3">{{ $quotations->links() }}</div>@endif
    </div>
</x-portal-layout>
