<x-portal-layout :title="$purpose === 'invite' ? 'Set up your account' : 'New password'">
    <div class="mx-auto max-w-md">
        <div class="card">
            <div class="card-body space-y-4">
                @if ($account === null)
                    <h1 class="text-xl font-semibold text-slate-900">This link no longer works</h1>
                    <p class="text-sm text-slate-600">It has run out or has already been used.
                        @if ($purpose === 'invite')
                            Please ask your contact at the company to send the invitation again.
                        @else
                            You can <a href="{{ route('portal.forgot') }}" class="text-brand-700 underline">ask for a new one</a>.
                        @endif
                    </p>
                    <p class="text-sm"><a href="{{ route('portal.login') }}" class="text-brand-700 hover:underline">Go to sign in</a></p>
                @else
                    <div>
                        <h1 class="text-xl font-semibold text-slate-900">{{ $purpose === 'invite' ? 'Welcome, '.$account->name : 'Choose a new password' }}</h1>
                        <p class="mt-1 text-sm text-slate-600">{{ $purpose === 'invite' ? 'Choose a password to open your customer portal account.' : 'For '.$account->email.'.' }} At least 10 characters, with upper- and lower-case letters and a number.</p>
                    </div>
                    <form method="POST" action="{{ $purpose === 'invite' ? route('portal.invitation.accept', ['token' => $token]) : route('portal.reset.save', ['token' => $token]) }}" class="space-y-4" novalidate>
                        @csrf
                        <input type="text" name="username" value="{{ $account->email }}" autocomplete="username" class="sr-only" tabindex="-1" aria-hidden="true" readonly>
                        <div>
                            <label for="password" class="label">Password</label>
                            <input id="password" name="password" type="password" required autocomplete="new-password" class="input" maxlength="200">
                            @error('password')<p class="error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="password_confirmation" class="label">The same again</label>
                            <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" class="input" maxlength="200">
                        </div>
                        <button type="submit" class="btn-primary w-full">{{ $purpose === 'invite' ? 'Open my account' : 'Save the new password' }}</button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</x-portal-layout>
