@php use App\Modules\Shared\Support\Format; @endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">Books and controls</h1>
        <p class="mt-1 max-w-3xl text-sm text-slate-500">The financial years the books are open for, locks that stop anything being entered on or before a day, and accounts frozen against new entries.</p>
    </div>

    @if ($notice)<div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{{ $notice }}</div>@endif

    <section class="card" aria-labelledby="c-years">
        <div class="card-header"><h2 id="c-years" class="text-sm font-semibold text-slate-900">Financial years</h2></div>
        <div class="card-body space-y-4">
            @if ($years->isEmpty())
                <p class="text-sm text-slate-600">The books have not begun yet. Choose the financial year they begin with: opening balances are dated its first day, and nothing can be dated before it.</p>
                @if ($canOpen)
                    <div class="flex flex-wrap items-end gap-3">
                        <div>
                            <label for="c-first" class="label">The books begin with</label>
                            <select id="c-first" wire:model="firstStartsOn" class="input w-64">
                                <option value="">Select…</option>
                                @foreach ($firstChoices as $c)<option value="{{ $c['starts_on'] }}">{{ $c['label'] }} (from {{ Format::date($c['starts_on']) }})</option>@endforeach
                            </select>
                        </div>
                        <button type="button" wire:click="openYear" class="btn-primary">Begin the books</button>
                    </div>
                @endif
            @else
                <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                    @foreach ($years as $year)
                        <li class="flex flex-wrap justify-between gap-2 px-4 py-2" wire:key="fy-{{ $year->id }}">
                            <span class="font-medium text-slate-900">{{ $year->label }} @if ($loop->first) <span class="badge bg-brand-50 text-brand-700">books begin</span> @endif</span>
                            <span class="tabular-nums text-slate-600">{{ $year->starts_on->format('d-m-Y') }} – {{ $year->ends_on->format('d-m-Y') }}</span>
                        </li>
                    @endforeach
                </ul>
                @if ($canOpen && $next)
                    <div class="flex flex-wrap items-center gap-3">
                        <button type="button" wire:click="openYear" class="btn-secondary">Open {{ $next['label'] }}</button>
                        <span class="text-xs text-slate-500">{{ Format::date($next['starts_on']) }} to {{ Format::date($next['ends_on']) }}. Closing a year (carrying the profit to capital) comes with the final accounts.</span>
                    </div>
                @endif
            @endif
            @error('year')<p class="error" role="alert">{{ $message }}</p>@enderror
        </div>
    </section>

    <section class="card" aria-labelledby="c-locks">
        <div class="card-header"><h2 id="c-locks" class="text-sm font-semibold text-slate-900">Book locks</h2></div>
        <div class="card-body space-y-4">
            <p class="text-sm text-slate-600">
                @if ($locks['company']) The company’s books are locked up to <strong>{{ $locks['company']->locked_through->format('d-m-Y') }}</strong> ({{ $locks['company']->reason }}). @else The company’s books are not locked. @endif
                @foreach ($locks['branches'] as $lock) {{ $lock->location?->name }}: locked up to <strong>{{ $lock->locked_through->format('d-m-Y') }}</strong>. @endforeach
            </p>
            @if ($canLock)
                <form wire:submit="saveLock" class="grid gap-3 sm:grid-cols-12" novalidate>
                    <div class="sm:col-span-3">
                        <label for="l-branch" class="label">For</label>
                        <select id="l-branch" wire:model="lockBranch" class="input">
                            <option value="">The whole company</option>
                            @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                        </select>
                        @error('branch')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-3">
                        <label for="l-through" class="label">Locked up to</label>
                        <input id="l-through" type="date" wire:model="lockThrough" max="{{ now()->subDay()->toDateString() }}" class="input">
                        <p class="help">Leave empty to lift the lock.</p>
                        @error('through')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-4">
                        <label for="l-reason" class="label">Why?</label>
                        <input id="l-reason" type="text" wire:model="lockReason" class="input" maxlength="500" autocomplete="off" placeholder="e.g. October GST return filed">
                        @error('reason')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div class="flex items-end sm:col-span-2"><button type="submit" class="btn-primary w-full">Save</button></div>
                </form>
            @endif
            @if ($lockHistory->isNotEmpty())
                <details class="text-sm">
                    <summary class="cursor-pointer text-slate-600">History of the locks</summary>
                    <ul class="mt-2 divide-y divide-slate-100">
                        @foreach ($lockHistory as $h)
                            <li class="flex flex-wrap justify-between gap-2 py-1.5" wire:key="lh-{{ $h->id }}">
                                <span>{{ $h->location?->name ?? 'Company' }}: {{ $h->locked_through ? 'locked up to '.$h->locked_through->format('d-m-Y') : 'unlocked' }} — {{ $h->reason }}</span>
                                <span class="text-xs text-slate-500">{{ $h->author?->name }} · {{ $h->created_at?->format('d-m-Y H:i') }}</span>
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </div>
    </section>

    <section class="card" aria-labelledby="c-frozen">
        <div class="card-header"><h2 id="c-frozen" class="text-sm font-semibold text-slate-900">Frozen accounts</h2></div>
        <div class="card-body space-y-4">
            @if ($frozen->isEmpty())
                <p class="text-sm text-slate-600">No account is frozen.</p>
            @else
                <ul class="divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                    @foreach ($frozen as $f)
                        <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-2" wire:key="fz-{{ $f->id }}">
                            <span><span class="font-medium text-slate-900">{{ $f->ledger?->name }}</span> <span class="text-xs text-slate-500">{{ $f->ledger?->code }} · {{ $f->reason }} · {{ $f->author?->name }}, {{ $f->created_at?->format('d-m-Y') }}</span></span>
                            @if ($canFreeze) <button type="button" wire:click="freeze(false, {{ $f->ledger_id }})" class="btn-ghost btn-sm">Thaw</button> @endif
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($canFreeze)
                <div class="grid gap-3 sm:grid-cols-12">
                    <div class="sm:col-span-5">
                        @if ($chosen)
                            <span class="label">Account</span>
                            <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                                <span class="truncate">{{ $chosen->code }} · {{ $chosen->name }}</span>
                            </div>
                        @else
                            <label for="f-search" class="label">Account to freeze or thaw</label>
                            <input id="f-search" type="search" wire:model.live.debounce.300ms="freezeSearch" class="input" autocomplete="off" placeholder="Name or code…">
                            @if ($hits->isNotEmpty())
                                <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                    @foreach ($hits as $hit)
                                        <li><button type="button" wire:click="chooseLedger({{ $hit->id }})" class="block w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $hit->code }} · {{ $hit->name }}</button></li>
                                    @endforeach
                                </ul>
                            @endif
                        @endif
                    </div>
                    <div class="sm:col-span-5">
                        <label for="f-reason" class="label">Why?</label>
                        <input id="f-reason" type="text" wire:model="freezeReason" class="input" maxlength="500" autocomplete="off" placeholder="e.g. bank account closed">
                        @error('reason')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <div class="flex items-end gap-2 sm:col-span-2">
                        <button type="button" wire:click="freeze(true)" class="btn-secondary btn-sm w-full">Freeze</button>
                    </div>
                </div>
                <p class="help">Thawing is also done here, with a reason: type it, then press Thaw on the account above.</p>
            @endif
        </div>
    </section>
</div>
