@php
    use App\Modules\Marketing\Enums\Channel;
@endphp
<x-portal-layout title="My account">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">My account</h1>
        <p class="mt-1 text-sm text-slate-600">{{ $account->name }} · {{ $account->email }} · {{ $customer }}</p>
    </div>

    <section class="card" aria-labelledby="a-prefs">
        <div class="card-header"><h2 id="a-prefs" class="text-sm font-semibold text-slate-900">How we may contact you</h2></div>
        <div class="card-body space-y-4 text-sm">
            @error('preference')<p class="error" role="alert">{{ $message }}</p>@enderror
            <ul class="divide-y divide-slate-100">
                @foreach ($preferences as $p)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <span>
                            <span class="font-medium text-slate-800">{{ $p['channel'] === Channel::Email ? 'News and offers by e-mail' : $p['channel']->label().' messages' }}</span>
                            <span class="block text-xs text-slate-500">{{ $p['address'] }} ·
                                @if ($p['status'] === 'opted_in') You said yes
                                @elseif ($p['status'] === 'opted_out') You said no — we do not write to this {{ $p['channel']->addressLabel() }} on this channel
                                @else Not chosen yet
                                @endif
                            </span>
                        </span>
                        <span class="flex gap-2">
                            @if ($p['may_opt_in'] && $p['status'] !== 'opted_in')
                                <form method="POST" action="{{ route('portal.account.preference') }}">@csrf<input type="hidden" name="channel" value="{{ $p['channel']->value }}"><input type="hidden" name="status" value="opted_in"><button type="submit" class="btn-secondary btn-sm min-h-9">Yes, please</button></form>
                            @endif
                            @if ($p['status'] !== 'opted_out')
                                <form method="POST" action="{{ route('portal.account.preference') }}">@csrf<input type="hidden" name="channel" value="{{ $p['channel']->value }}"><input type="hidden" name="status" value="opted_out"><button type="submit" class="btn-secondary btn-sm min-h-9">No, thank you</button></form>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            <p class="help">“No” stops every message on that channel, including messages about your orders. A mobile number is switched on for WhatsApp or SMS only once it has been confirmed — please ask us.</p>
        </div>
    </section>

    <section class="card" aria-labelledby="a-pass">
        <div class="card-header"><h2 id="a-pass" class="text-sm font-semibold text-slate-900">Change your password</h2></div>
        <form method="POST" action="{{ route('portal.account.password') }}" class="card-body grid gap-4 sm:grid-cols-3" novalidate>
            @csrf
            <input type="text" name="username" value="{{ $account->email }}" autocomplete="username" class="sr-only" tabindex="-1" aria-hidden="true" readonly>
            <div>
                <label for="a-current" class="label">Current password</label>
                <input id="a-current" name="current_password" type="password" autocomplete="current-password" class="input" maxlength="200">
                @error('current_password')<p class="error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="a-new" class="label">New password</label>
                <input id="a-new" name="password" type="password" autocomplete="new-password" class="input" maxlength="200">
                @error('password')<p class="error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="a-again" class="label">The same again</label>
                <input id="a-again" name="password_confirmation" type="password" autocomplete="new-password" class="input" maxlength="200">
            </div>
            <div class="flex justify-end sm:col-span-3"><button type="submit" class="btn-primary">Change the password</button></div>
        </form>
    </section>
</x-portal-layout>
