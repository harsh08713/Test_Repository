@props(['title' => null, 'company' => null])
@php
    $account = auth('portal')->user();
    $companyName = $company ?? ($account !== null ? \App\Modules\Shared\Models\Company::withoutGlobalScopes(\App\Modules\Shared\Models\Scopes\Tenancy::SCOPES)->whereKey($account->company_id)->value('name') : null) ?? config('app.name');
    $tickets = $account !== null && app(\App\Modules\Portal\Services\PortalAccess::class)->mayUseTickets($account);
    $links = $account === null ? [] : array_filter([
        ['Home', 'portal.home', 'portal.home'],
        ['Quotations', 'portal.quotations.index', 'portal.quotations.*'],
        ['Orders', 'portal.orders.index', 'portal.orders.*'],
        ['Invoices', 'portal.invoices.index', 'portal.invoices.*'],
        $tickets ? ['Support', 'portal.tickets.index', 'portal.tickets.*'] : null,
        ['My account', 'portal.account', 'portal.account*'],
    ]);
@endphp
<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-100">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title ? $title.' · ' : '' }}{{ $companyName }} customer portal</title>
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('icons/favicon-32.png') }}">
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-full font-sans text-slate-800 antialiased">
    <header class="bg-navy-900 text-white">
        <div class="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-3 px-4 py-3">
            <a href="{{ $account ? route('portal.home') : route('portal.login') }}" class="flex min-h-11 items-center gap-3">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-600 font-bold">{{ \Illuminate\Support\Str::substr($companyName, 0, 1) }}</span>
                <span class="leading-tight"><span class="block text-sm font-bold">{{ $companyName }}</span><span class="block text-xs text-slate-300">Customer portal</span></span>
            </a>
            @if ($account)
                <div class="flex items-center gap-3 text-sm">
                    <span class="hidden text-slate-300 sm:inline">{{ $account->name }}</span>
                    <form method="POST" action="{{ route('portal.logout') }}">
                        @csrf
                        <button type="submit" class="min-h-10 rounded-md border border-white/30 px-3 text-sm hover:bg-white/10">Sign out</button>
                    </form>
                </div>
            @endif
        </div>
        @if ($links !== [])
            <nav aria-label="Portal" class="border-t border-white/10">
                {{-- one row that scrolls sideways on a phone, instead of two rows of links pushing the page down --}}
                <ul class="mx-auto flex max-w-5xl gap-x-1 overflow-x-auto overscroll-x-contain px-2 text-sm sm:flex-wrap sm:overflow-visible">
                    @foreach ($links as [$label, $route, $pattern])
                        <li class="shrink-0"><a href="{{ route($route) }}" @class(['inline-flex min-h-11 items-center whitespace-nowrap px-3', 'border-b-2 border-brand-200 font-semibold text-white' => request()->routeIs($pattern), 'text-slate-300 hover:text-white' => ! request()->routeIs($pattern)]) @if (request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a></li>
                    @endforeach
                </ul>
            </nav>
        @endif
    </header>

    <main class="mx-auto max-w-5xl space-y-5 px-4 py-6">
        @if (session('status'))
            <div role="status" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>
        @endif
        @if ($errors->has('portal'))
            <div role="alert" class="rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">{{ $errors->first('portal') }}</div>
        @endif

        {{ $slot }}
    </main>

    <footer class="mx-auto max-w-5xl px-4 pb-[max(2rem,env(safe-area-inset-bottom))] text-xs text-slate-500">
        You see the records {{ $companyName }} keeps for your company. Questions about them? Raise a support ticket or contact your usual person.
    </footer>
    <p class="px-4 py-6 text-center text-xs text-slate-500">Powered by {{ config('zenvanta.brand.product') }}</p>
</body>
</html>
