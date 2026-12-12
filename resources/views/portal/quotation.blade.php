@php
    use App\Modules\Portal\Services\PortalAccess;
    use App\Modules\Sales\Enums\QuotationState;
    use App\Modules\Shared\Support\Format;
@endphp
<x-portal-layout :title="'Quotation '.$q->displayNumber()">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500"><a href="{{ route('portal.quotations.index') }}" class="hover:text-brand-700">Quotations</a></p>
            <h1 class="mt-1 text-2xl font-semibold text-slate-900">Quotation {{ $q->displayNumber() }}</h1>
            <p class="mt-1 text-sm text-slate-600">Sent {{ Format::date($q->sent_at) }} · valid until {{ Format::date($q->valid_until) }} · <strong>{{ PortalAccess::quotationLabel($q) }}</strong></p>
        </div>
        <a href="{{ route('portal.quotations.pdf', $q->id) }}" class="btn-secondary">Download PDF</a>
    </div>

    @if ($q->state === QuotationState::Accepted)
        <p class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">Accepted {{ Format::dateTime($q->accepted_at) }}{{ $q->accepted_note ? ' — “'.$q->accepted_note.'”' : '' }}.</p>
    @elseif ($q->state === QuotationState::Declined)
        <p class="rounded-md border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-700">Declined {{ Format::dateTime($q->declined_at) }}{{ $q->declined_reason ? ' — “'.$q->declined_reason.'”' : '' }}.</p>
    @endif

    @include('portal.partials.lines', ['doc' => $q])

    @if ($q->terms)
        <section class="card" aria-labelledby="q-terms">
            <div class="card-header"><h2 id="q-terms" class="text-sm font-semibold text-slate-900">Terms</h2></div>
            <p class="card-body whitespace-pre-line text-sm text-slate-700">{{ $q->terms }}</p>
        </section>
    @endif

    @if ($answerable)
        <section class="card" aria-labelledby="q-answer">
            <div class="card-header"><h2 id="q-answer" class="text-sm font-semibold text-slate-900">Your answer</h2></div>
            <div class="card-body grid gap-6 md:grid-cols-2">
                <form method="POST" action="{{ route('portal.quotations.accept', $q->id) }}" class="space-y-3" novalidate>
                    @csrf
                    <label for="q-note" class="label">Accept — anything we should know? (optional)</label>
                    <textarea id="q-note" name="note" rows="3" maxlength="500" class="input" placeholder="Your purchase order number follows by e-mail">{{ old('note') }}</textarea>
                    <p class="help">Accepting is recorded in your name, with the time. We confirm the order separately.</p>
                    <button type="submit" class="btn-primary">Accept the quotation</button>
                </form>
                <form method="POST" action="{{ route('portal.quotations.decline', $q->id) }}" class="space-y-3" novalidate>
                    @csrf
                    <label for="q-reason" class="label">Decline — please tell us why</label>
                    <textarea id="q-reason" name="reason" rows="3" maxlength="500" class="input" placeholder="Price, delivery date, a change of plan…">{{ old('reason') }}</textarea>
                    @error('reason')<p class="error" role="alert">{{ $message }}</p>@enderror
                    <button type="submit" class="btn-secondary">Decline the quotation</button>
                </form>
            </div>
        </section>
    @elseif ($q->state === QuotationState::Sent && ! $mayAnswer)
        <p class="text-sm text-slate-600">To accept or discuss this quotation, please reply to your contact at the company.</p>
    @endif
</x-portal-layout>
