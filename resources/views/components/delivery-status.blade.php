@props(['status'])
@php
    $label = \App\Modules\Delivery\Models\Shipment::STATUSES[$status] ?? $status;
    $tone = match ($status) {
        'delivered' => 'bg-emerald-100 text-emerald-800',
        'out_for_delivery' => 'bg-sky-100 text-sky-800',
        'dispatched', 'in_transit' => 'bg-indigo-100 text-indigo-800',
        'failed_attempt' => 'bg-amber-100 text-amber-800',
        'returned', 'lost' => 'bg-rose-100 text-rose-800',
        'cancelled' => 'bg-slate-200 text-slate-700',
        default => 'bg-slate-100 text-slate-700',
    };
@endphp
<span {{ $attributes->merge(['class' => 'badge '.$tone]) }} data-status="{{ $status }}">{{ $label }}</span>
