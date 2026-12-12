@props(['active' => null, 'values' => null, 'id' => 'filters', 'align' => 'center'])

{{--
    The filters of a list. From 640 px up they are laid out exactly as before. On a phone, only the part passed as `primary` (the search box)
    stays on the screen, and the rest sits behind one "Filters" button that says how many are set, so the first rows are not pushed a whole
    screen down.

        <x-filters :values="[$owner, $status, $from]" id="lead-filters">
            <x-slot:primary> …search… </x-slot:primary>
            …the other fields; on a phone each fills its half of a two-column panel (app.css), a row that needs both columns takes `col-span-2`…
        </x-filters>

    The count on the button is how many of `values` are set (not '', null, false or an empty list) — pass the filter properties whose "any" is
    empty. A list whose filters have other defaults works the number out itself and passes `active` instead.

    `align="end"` lines the fields up by their bottom edge, for a bar whose fields carry a visible label above them.

    Alpine keeps "open"; the panel is hidden before Alpine starts, so there is no flash of the full list of fields.
--}}
@php
    $count = $active ?? collect((array) $values)->filter(fn ($value) => ! in_array($value, ['', null, false, []], true))->count();
@endphp
<div x-data="{ open: false }" {{ $attributes->class(['flex flex-1 flex-wrap gap-3', 'items-end' => $align === 'end', 'items-center' => $align !== 'end']) }}>
    @isset($primary)
        <div @class(['flex min-w-0 flex-1 gap-3 sm:contents', 'items-end' => $align === 'end', 'items-center' => $align !== 'end'])>{{ $primary }}</div>
    @endisset

    <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open" aria-controls="{{ $id }}" class="btn-secondary shrink-0 sm:hidden">
        <x-icon name="adjustments" class="size-4" /> Filters
        @if ($count > 0)
            <span class="badge bg-brand-600 text-white">{{ $count }}</span>
        @endif
    </button>

    <div id="{{ $id }}" x-bind:class="{ 'max-sm:grid': open }" class="hidden w-full grid-cols-2 gap-2 filters-panel sm:contents">
        {{ $slot }}
    </div>
</div>
