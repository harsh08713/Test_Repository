{{-- One figure on a module dashboard: label, value, a line under it, a coloured mark; a link when there is a list behind the figure. --}}
@php
    $tones = [
        'blue' => ['bg-sky-50 text-sky-600 ring-sky-100', 'bg-sky-500'],
        'green' => ['bg-emerald-50 text-emerald-600 ring-emerald-100', 'bg-emerald-500'],
        'amber' => ['bg-amber-50 text-amber-600 ring-amber-100', 'bg-amber-500'],
        'rose' => ['bg-rose-50 text-rose-600 ring-rose-100', 'bg-rose-500'],
        'violet' => ['bg-violet-50 text-violet-600 ring-violet-100', 'bg-violet-500'],
        'slate' => ['bg-slate-50 text-slate-500 ring-slate-100', 'bg-slate-300'],
    ];
    [$chip, $dot] = $tones[$tone ?? 'slate'];
    $tag = empty($url) ? 'div' : 'a';
@endphp
<{{ $tag }} @if (! empty($url)) href="{{ $url }}" @if (! str_starts_with($url, '#')) wire:navigate @endif @endif data-stat="{{ $key }}" title="{{ $title ?? '' }}"
    class="card group flex items-start justify-between gap-3 px-5 py-4 {{ empty($url) ? '' : 'transition hover:-translate-y-0.5 hover:border-brand-200 hover:shadow-md' }}">
    <span class="min-w-0">
        <span class="flex items-center gap-2 text-xs font-medium uppercase tracking-wide text-slate-500"><span class="size-1.5 shrink-0 rounded-full {{ $dot }}"></span>{{ $label }}</span>
        <span class="mt-1.5 block truncate text-2xl font-bold tracking-tight text-slate-900" data-value>{{ $value }}</span>
        @if (! empty($sub))<span class="mt-0.5 block text-xs text-slate-500">{{ $sub }}</span>@endif
    </span>
    <span class="flex size-10 shrink-0 items-center justify-center rounded-full ring-4 {{ $chip }}">
        <x-icon :name="$icon ?? (empty($url) ? 'chart-bar' : 'arrow-right')" class="size-5" />
    </span>
</{{ $tag }}>
