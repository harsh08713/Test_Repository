<!DOCTYPE html>
<html lang="en" class="h-full bg-canvas">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ isset($title) ? $title.' · ' : '' }}{{ config('app.name') }}</title>
    @include('layouts.partials.pwa-head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
{{-- "nav" is the menu drawer of a phone or tablet. It closes itself when the window grows to desktop width, where the menu is always shown. --}}
<body class="h-full font-sans text-slate-800 antialiased" x-data="{ nav: false }" x-on:keydown.escape.window="nav = false"
      x-init="window.matchMedia('(min-width: 1024px)').addEventListener('change', (e) => { if (e.matches) nav = false })">
    @php
        $me = auth()->user();
        $navigation = app(\App\Modules\Shared\Services\NavigationMenu::class);
        $menu = $navigation->for($me, request());
        $tabs = $navigation->tabs($me, request(), $menu);
        $initials = \Illuminate\Support\Str::of($me->name)->explode(' ')->map(fn ($p) => \Illuminate\Support\Str::substr($p, 0, 1))->take(2)->implode('');
        $role = $me->roles->pluck('name')->first() ?? 'No role';
    @endphp

    {{-- Mobile backdrop --}}
    <div x-show="nav" x-transition.opacity x-on:click="nav = false" class="fixed inset-0 z-30 bg-navy-950/60 backdrop-blur-sm lg:hidden" x-cloak></div>

    {{-- Sidebar: always on the left from 1024 px; below that a drawer, and while it is open a modal dialog (ui.js keeps the focus inside it and the page still). --}}
    <aside id="main-nav" class="fixed inset-y-0 left-0 z-40 flex w-72 max-w-[85vw] -translate-x-full flex-col bg-gradient-to-b from-navy-900 to-navy-950 pl-[env(safe-area-inset-left)] text-slate-300 shadow-2xl transition-transform duration-200 lg:w-64 lg:translate-x-0 lg:shadow-none"
           x-bind:class="{ 'translate-x-0': nav }" aria-label="Main navigation"
           x-bind:role="nav ? 'dialog' : null" x-bind:aria-modal="nav ? 'true' : null">
        <div class="flex h-16 shrink-0 items-center gap-3 px-5 pt-[env(safe-area-inset-top)] lg:pt-0">
            <span class="min-w-0 flex-1">
                <img src="{{ asset('brand/zenvanta-compact-dark-bg.svg') }}" alt="{{ config('app.name') }}" width="3346" height="877" class="h-9 w-auto max-w-full">
            </span>
            <button type="button" x-on:click="nav = false" data-dialog-focus class="-mr-2 flex size-10 items-center justify-center rounded-lg text-slate-300 hover:bg-white/10 hover:text-white lg:hidden">
                <x-icon name="x" class="size-5" /><span class="sr-only">Close</span>
            </button>
        </div>

        {{-- Company and branch: in the header from 1024 px, here on a phone or tablet so the header keeps to one row. --}}
        <div class="mx-3 mb-1 shrink-0 rounded-xl bg-white/5 px-3 py-3 ring-1 ring-white/10 lg:hidden">
            <p class="mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-400">Working in</p>
            <x-shared::context-switcher prefix="nav-ctx" stacked />
        </div>

        <nav class="flex-1 space-y-6 overflow-y-auto overscroll-contain px-3 py-4 [scrollbar-color:rgb(255_255_255/0.15)_transparent] [scrollbar-width:thin]" data-main-menu>
            @foreach ($menu as $section)
                <div>
                    <p class="px-3 text-[11px] font-semibold uppercase tracking-[0.08em] text-slate-500">{{ $section['section'] }}</p>
                    <ul class="mt-2 space-y-0.5">
                        @foreach ($section['items'] as $item)
                            <li>
                                @if ($item['soon'])
                                    <span class="flex cursor-not-allowed items-center gap-3 rounded-lg px-3 py-2 text-[13.5px] font-medium text-slate-500" title="On the roadmap, not built yet">
                                        <x-icon :name="$item['icon']" class="size-5 text-slate-600" />
                                        <span class="flex-1">{{ $item['label'] }}</span>
                                        <span class="rounded-full bg-white/5 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-400">Soon</span>
                                    </span>
                                @else
                                    <a href="{{ $item['url'] }}" wire:navigate
                                       @class([
                                           'group relative flex min-h-10 items-center gap-3 rounded-lg px-3 py-2 text-[13.5px] font-medium transition-colors lg:min-h-0',
                                           'bg-white/10 text-white shadow-[inset_0_1px_0_rgb(255_255_255/0.06)] before:absolute before:inset-y-2 before:left-0 before:w-[3px] before:rounded-r-full before:bg-accent-500' => $item['active'],
                                           'text-slate-300 hover:bg-white/5 hover:text-white' => ! $item['active'],
                                       ])
                                       @if ($item['active']) aria-current="page" @endif>
                                        <x-icon :name="$item['icon']" class="size-5 shrink-0 {{ $item['active'] ? 'text-accent-400' : 'text-slate-400 group-hover:text-slate-200' }}" />
                                        <span class="truncate">{{ $item['label'] }}</span>
                                    </a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </nav>

        {{-- Who is signed in (desktop; on a phone the account menu in the header says it). --}}
        <div class="hidden shrink-0 items-center gap-3 border-t border-white/10 px-5 py-3.5 lg:flex">
            <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-brand-400 to-brand-700 text-xs font-semibold text-white ring-2 ring-white/10">{{ $initials }}</span>
            <span class="min-w-0 leading-tight">
                <span class="block truncate text-sm font-medium text-white">{{ $me->name }}</span>
                <span class="block truncate text-xs text-slate-400">{{ $role }}</span>
            </span>
        </div>

        <div class="shrink-0 border-t border-white/10 px-3 py-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] lg:hidden">
            <a href="{{ route('account.tabs') }}" wire:navigate class="flex min-h-10 items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium text-slate-300 hover:bg-white/5 hover:text-white">
                <x-icon name="cog" class="size-5 text-slate-400" /> Choose the tabs at the bottom
            </a>
        </div>
    </aside>

    <div class="lg:pl-64">
        {{-- Top bar: one row on a phone (back or menu, search, notifications, account); company and branch join it from 1024 px. --}}
        <header class="sticky top-0 z-20 flex min-h-16 flex-wrap items-center gap-x-2 gap-y-2 border-b border-slate-200/80 bg-white/85 px-3 pb-2 pt-[max(0.5rem,env(safe-area-inset-top))] shadow-xs backdrop-blur-md sm:gap-x-3 sm:px-6">
            {{-- An app opened from the home screen has no browser back button: it gets one here (resources/js/pwa.js says whether it is installed). --}}
            <div class="contents" x-data="pwaShell()" x-on:pwa-change.window="sync($event.detail)">
                <button type="button" x-show="installed && canGoBack" x-cloak x-on:click="history.back()" data-app-back
                        class="flex size-10 shrink-0 items-center justify-center rounded-lg text-slate-600 hover:bg-slate-100" aria-label="Back">
                    <x-icon name="arrow-left" />
                </button>
                <button type="button" x-show="! (installed && canGoBack)" x-on:click="nav = true" aria-controls="main-nav" x-bind:aria-expanded="nav"
                        class="flex size-10 shrink-0 items-center justify-center rounded-lg text-slate-600 hover:bg-slate-100 lg:hidden" aria-label="Open navigation">
                    <x-icon name="menu" />
                </button>
            </div>
            <a href="{{ route('dashboard') }}" wire:navigate class="flex size-10 shrink-0 items-center justify-center rounded-lg lg:hidden" aria-label="{{ config('app.name') }} home">
                <img src="{{ asset('brand/zenvanta-mark.svg') }}" alt="" width="32" height="32" class="size-8">
            </a>
            <div class="flex min-w-0 flex-1 justify-center"><livewire:analytics.search-box /></div>
            <div class="hidden lg:block"><x-shared::context-switcher /></div>
            <livewire:shared.notification-bell />

            {{-- User menu --}}
            <div class="relative" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
                <button type="button" class="flex min-h-10 items-center gap-2 rounded-lg p-1 pr-2 hover:bg-slate-100" x-on:click="open = ! open" aria-haspopup="menu" x-bind:aria-expanded="open" aria-label="Account: {{ $me->name }}">
                    <span class="flex size-8 items-center justify-center rounded-full bg-gradient-to-br from-brand-500 to-brand-700 text-xs font-semibold text-white ring-2 ring-white shadow-sm">{{ $initials }}</span>
                    <span class="hidden text-left leading-tight sm:block">
                        <span class="block max-w-32 truncate text-sm font-medium text-slate-800">{{ $me->name }}</span>
                        <span class="block max-w-32 truncate text-xs text-slate-500">{{ $role }}</span>
                    </span>
                    <x-icon name="chevron-down" class="hidden size-4 text-slate-400 sm:block" />
                </button>
                <div x-show="open" x-cloak x-transition class="absolute right-0 top-full z-30 mt-2 w-60 overflow-hidden rounded-xl border border-slate-200 bg-white py-1 shadow-xl" role="menu">
                    <div class="border-b border-slate-100 px-3 py-2 sm:hidden">
                        <p class="truncate text-sm font-medium text-slate-800">{{ $me->name }}</p>
                        <p class="truncate text-xs text-slate-500">{{ $role }}</p>
                    </div>
                    {{-- Install as an app: a button where the browser offers one, a hint where it does not (Safari). See resources/js/pwa.js. --}}
                    <div x-data="pwaShell()" x-on:pwa-change.window="sync($event.detail)" x-show="canInstall || showIosHint" x-cloak class="border-b border-slate-100">
                        <button type="button" x-show="canInstall" x-on:click="install(); open = false" class="flex min-h-10 w-full items-center gap-2 px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50" role="menuitem">
                            <x-icon name="download" class="size-4 text-slate-400" /> Install app
                        </button>
                        <p x-show="showIosHint && ! canInstall" class="px-3 py-2 text-xs text-slate-600">To install on this device, tap Share, then &ldquo;Add to Home Screen&rdquo;.</p>
                    </div>
                    <a href="{{ route('account.tabs') }}" wire:navigate class="flex min-h-10 w-full items-center gap-2 px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50" role="menuitem">
                        <x-icon name="cog" class="size-4 text-slate-400" /> Phone tabs
                    </a>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="flex min-h-10 w-full items-center gap-2 px-3 py-2 text-left text-sm text-slate-700 hover:bg-slate-50" role="menuitem">
                            <x-icon name="logout" class="size-4 text-slate-400" /> Sign out
                        </button>
                    </form>
                </div>
            </div>
        </header>

        <main class="app-main mx-auto max-w-[96rem] px-4 pt-6 sm:px-6 lg:px-8 lg:pt-8">
            <x-flash :page="$slot" />
            {{ $slot }}
        </main>
    </div>

    @include('layouts.partials.app-tabs', ['tabs' => $tabs])
    @include('layouts.partials.pwa-status')
</body>
</html>
