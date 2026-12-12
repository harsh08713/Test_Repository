<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>{{ isset($title) ? $title.' · ' : '' }}{{ config('app.name') }}</title>
    @include('layouts.partials.pwa-head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full bg-navy-950 font-sans text-slate-800 antialiased">
    {{-- Soft light behind the card: decoration only. --}}
    <div aria-hidden="true" class="pointer-events-none fixed inset-0 overflow-hidden">
        <div class="absolute -top-40 left-1/2 size-[42rem] -translate-x-1/2 rounded-full bg-brand-600/25 blur-3xl"></div>
        <div class="absolute -bottom-48 -right-32 size-[30rem] rounded-full bg-accent-500/15 blur-3xl"></div>
        <img src="{{ asset('brand/zenvanta-mark-dark-bg.svg') }}" alt="" class="absolute -bottom-24 -left-24 hidden size-[34rem] opacity-[0.07] md:block">
    </div>
    <div class="relative flex min-h-dvh items-center justify-center px-4 py-8 sm:py-12">
        <div class="w-full max-w-md">
            <div class="mb-8 text-center">
                <h1 class="sr-only">{{ config('zenvanta.brand.product') }}</h1>
                <img src="{{ asset('brand/zenvanta-stacked-dark-bg.svg') }}" alt="" class="mx-auto h-36 w-auto max-w-full sm:h-44">
                <p class="mt-3 text-[11px] font-semibold uppercase tracking-[0.14em] text-slate-300">{{ config('zenvanta.brand.tagline') }}</p>
            </div>
            <div class="rounded-2xl bg-white p-6 shadow-2xl ring-1 ring-white/10 sm:p-8">
                {{ $slot }}
            </div>
            <p class="mt-6 text-center text-xs text-slate-400">{{ config('zenvanta.brand.product') }} by {{ config('zenvanta.brand.vendor') }}</p>
        </div>
    </div>

    @include('layouts.partials.pwa-status')
</body>
</html>
