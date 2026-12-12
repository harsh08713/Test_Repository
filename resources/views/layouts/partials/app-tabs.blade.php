{{--
    The tabs at the bottom of a phone or tablet screen (under 1024 px, where the menu is a drawer): four screens of the person's own menu
    (NavigationMenu::tabs) and "Menu" for the rest. Thumb-reachable, clear of the home bar (safe-area inset), hidden while the on-screen
    keyboard is up (ui.js marks <html class="typing">, app.css hides it). The "Phone tabs" page draws the same bar as a preview.

        @include('layouts.partials.app-tabs', ['tabs' => $tabs])                    the real bar (layouts/app)
        @include('layouts.partials.app-tabs', ['tabs' => $tabs, 'preview' => true])  a picture of it, nothing to press
--}}
@php
    $preview ??= false;
    $columns = 'grid-template-columns: repeat('.(count($tabs) + 1).', minmax(0, 1fr))';
    $cell = 'relative flex min-h-14 w-full flex-col items-center justify-center gap-0.5 px-1 pt-1.5 pb-1 text-[11px] font-semibold leading-tight';
@endphp

@if ($preview)
    <div class="overflow-hidden rounded-md border border-slate-300 bg-white shadow-sm" aria-hidden="true" data-tab-preview>
        <ul class="grid" style="{{ $columns }}">
            @foreach ($tabs as $tab)
                <li class="{{ $cell }} text-slate-700"><x-icon :name="$tab['icon']" class="size-6 text-slate-500" /><span class="max-w-full truncate">{{ $tab['label'] }}</span></li>
            @endforeach
            <li class="{{ $cell }} text-slate-700"><x-icon name="menu" class="size-6 text-slate-500" /><span>Menu</span></li>
        </ul>
    </div>
@else
    <nav id="app-tabs" aria-label="Tabs" class="fixed inset-x-0 bottom-0 z-20 border-t border-slate-200 bg-white/95 pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)] pr-[env(safe-area-inset-right)] shadow-[0_-4px_16px_rgb(16_24_40/0.06)] backdrop-blur-md lg:hidden">
        <ul class="mx-auto grid max-w-xl" style="{{ $columns }}">
            @foreach ($tabs as $tab)
                <li>
                    <a href="{{ $tab['url'] }}" wire:navigate data-tab="{{ $tab['key'] }}"
                       @class([
                           $cell,
                           'text-brand-700 before:absolute before:inset-x-5 before:top-0 before:h-[3px] before:rounded-b-full before:bg-brand-600' => $tab['active'],
                           'text-slate-600 pointer-fine:hover:text-slate-900' => ! $tab['active'],
                       ])
                       @if ($tab['active']) aria-current="page" @endif>
                        <x-icon :name="$tab['icon']" class="size-6 {{ $tab['active'] ? 'text-brand-600' : 'text-slate-500' }}" />
                        <span class="max-w-full truncate">{{ $tab['label'] }}</span>
                    </a>
                </li>
            @endforeach
            <li>
                <button type="button" x-on:click="nav = true" aria-controls="main-nav" x-bind:aria-expanded="nav" data-tab="menu"
                        class="{{ $cell }} text-slate-600 pointer-fine:hover:text-slate-900">
                    <x-icon name="menu" class="size-6 text-slate-500" />
                    <span>Menu</span>
                </button>
            </li>
        </ul>
    </nav>
@endif
