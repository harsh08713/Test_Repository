<x-portal-layout title="Sign in">
    <div class="mx-auto max-w-md">
        <div class="card">
            <div class="card-body space-y-4">
                <div>
                    <h1 class="text-xl font-semibold text-slate-900">Sign in to the customer portal</h1>
                    <p class="mt-1 text-sm text-slate-600">Your quotations, orders, invoices and support tickets. Use the e-mail address your invitation was sent to.</p>
                </div>
                <form method="POST" action="{{ route('portal.login.attempt') }}" class="space-y-4" novalidate>
                    @csrf
                    <div>
                        <label for="email" class="label">E-mail address</label>
                        <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="username" class="input" maxlength="150">
                        @error('email')<p class="error" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="password" class="label">Password</label>
                        <input id="password" name="password" type="password" required autocomplete="current-password" class="input" maxlength="200">
                        @error('password')<p class="error" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="btn-primary w-full">Sign in</button>
                </form>
                <p class="text-sm"><a href="{{ route('portal.forgot') }}" class="inline-flex min-h-8 items-center text-brand-700 hover:underline">Forgotten your password?</a></p>
            </div>
        </div>
        <p class="mt-4 text-center text-xs text-slate-500">No account? Ask your contact at the company to invite you. Staff sign in <a href="{{ route('login') }}" class="underline">here</a>.</p>
    </div>
</x-portal-layout>
