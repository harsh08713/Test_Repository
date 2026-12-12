<x-portal-layout title="Forgotten password">
    <div class="mx-auto max-w-md">
        <div class="card">
            <div class="card-body space-y-4">
                <div>
                    <h1 class="text-xl font-semibold text-slate-900">Choose a new password</h1>
                    <p class="mt-1 text-sm text-slate-600">Give the e-mail address you sign in with. If it has a portal account, we e-mail it a link that works for an hour.</p>
                </div>
                <form method="POST" action="{{ route('portal.forgot.send') }}" class="space-y-4" novalidate>
                    @csrf
                    <div>
                        <label for="email" class="label">E-mail address</label>
                        <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="username" class="input" maxlength="150">
                        @error('email')<p class="error" role="alert">{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="btn-primary w-full">E-mail me a link</button>
                </form>
                <p class="text-sm"><a href="{{ route('portal.login') }}" class="text-brand-700 hover:underline">Back to sign in</a></p>
            </div>
        </div>
    </div>
</x-portal-layout>
