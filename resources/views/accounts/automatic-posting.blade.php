@php use App\Modules\Shared\Support\Format; @endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div>
        <h1 class="text-2xl font-semibold text-slate-900">Automatic posting</h1>
        <p class="mt-1 max-w-3xl text-sm text-slate-500">Sales put in the books by themselves: every issued invoice becomes a sales voucher and every approved return a credit note voucher, under its own number, with the accounts set here. A cancelled invoice’s voucher is reversed. Nobody types them, so nobody approves them again: the invoice or the return was approved.</p>
    </div>

    @if ($notice)<div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800" role="status">{{ $notice }}</div>@endif

    <section class="card" aria-labelledby="p-start">
        <div class="card-header"><h2 id="p-start" class="text-sm font-semibold text-slate-900">When sales start posting themselves</h2></div>
        <div class="card-body space-y-3">
            <p class="text-sm text-slate-600">
                @if ($saved) Invoices and returns dated from <strong>{{ Format::date($saved) }}</strong> are posted automatically. @else Automatic posting is <strong>off</strong>: invoices and returns are not in the books unless someone journals them. @endif
                @if ($booksStart) The books begin on {{ Format::date($booksStart) }}. @else The books have not begun yet (Books and controls). @endif
                @foreach ($posted as $type => $n) <span class="badge bg-slate-100 text-slate-700">{{ $type === 'sales' ? 'Sales' : 'Credit notes' }}: {{ $n }} posted</span> @endforeach
            </p>
            @if ($canEdit)
                <form wire:submit="saveStart" class="flex flex-wrap items-end gap-3" novalidate>
                    <div>
                        <label for="p-from" class="label">Post sales from</label>
                        <input id="p-from" type="date" wire:model="startOn" min="{{ $booksStart }}" class="input w-48">
                    </div>
                    <button type="submit" class="btn-primary">Save</button>
                    <p class="help w-full">Leave empty to switch it off. Anything you have already journalled by hand must be dated before this day, or it would be in the books twice.</p>
                    @error('startOn')<p class="error w-full" role="alert">{{ $message }}</p>@enderror
                </form>
            @endif
        </div>
    </section>

    <section class="card" aria-labelledby="p-accounts">
        <div class="card-header"><h2 id="p-accounts" class="text-sm font-semibold text-slate-900">Accounts</h2></div>
        <form wire:submit="saveAccounts" class="card-body space-y-4" novalidate>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach ($definitions as $rule => $definition)
                    <div wire:key="acc-{{ $rule }}">
                        <label for="acc-{{ $rule }}" class="label">{{ $definition['label'] }}</label>
                        <select id="acc-{{ $rule }}" wire:model="accounts.{{ $rule }}" class="input" @disabled(! $canEdit)>
                            <option value="">{{ $rule === 'sales_return' ? 'The sales account (no account of its own)' : 'Not set' }}</option>
                            @foreach ($eligible[$rule] as $ledger)<option value="{{ $ledger->id }}">{{ $ledger->name }} ({{ $ledger->code }})</option>@endforeach
                        </select>
                        <p class="help">{{ $definition['help'] }}</p>
                        @error('accounts.'.$rule)<p class="error" role="alert">{{ $message }}</p>@enderror
                    </div>
                @endforeach
            </div>
            <p class="text-xs text-slate-500">The list offers approved, active accounts under a group of the right kind: sales under income, output GST under liabilities (Duties & Taxes), round-off under income or expenses. Make a new account on the Ledgers screen.</p>
            @if ($canEdit)<div><button type="submit" class="btn-primary">Save the accounts</button></div>@endif
        </form>
    </section>

    <section class="card" aria-labelledby="p-exceptions">
        <div class="card-header"><h2 id="p-exceptions" class="text-sm font-semibold text-slate-900">Exceptions by item group or item</h2><span class="text-xs text-slate-500">{{ $exceptions->count() }}</span></div>
        <div class="card-body space-y-4">
            <p class="text-sm text-slate-600">A line is posted to the most specific account set: the item’s own, else its item group’s (the nearest group up the tree), else the company’s above.</p>
            @if ($exceptions->isNotEmpty())
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>For</th><th>Item or group</th><th>Account</th>@if ($canEdit)<th><span class="sr-only">Remove</span></th>@endif</tr></thead>
                        <tbody>
                            @foreach ($exceptions as $rule)
                                <tr wire:key="ex-{{ $rule->id }}">
                                    <td>{{ $definitions[$rule->rule]['label'] }}</td>
                                    <td>@if ($rule->item) Item {{ $rule->item->code }} – {{ $rule->item->name }} @else Group {{ $rule->itemGroup?->name }} @endif</td>
                                    <td>{{ $rule->ledger?->name }}</td>
                                    @if ($canEdit)<td class="text-right"><button type="button" wire:click="removeRule({{ $rule->id }})" wire:confirm="Remove this exception? What is posted from now on uses the next account up." class="btn-ghost min-h-7 text-rose-700">Remove</button></td>@endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @if ($canEdit)
                <form wire:submit="addException" class="grid gap-3 sm:grid-cols-12" novalidate>
                    <div class="sm:col-span-2">
                        <label for="ex-rule" class="label">For</label>
                        <select id="ex-rule" wire:model.live="exRule" class="input"><option value="sales">Sales</option><option value="sales_return">Sales returns</option></select>
                    </div>
                    <div class="sm:col-span-2">
                        <label for="ex-scope" class="label">Of</label>
                        <select id="ex-scope" wire:model.live="exScope" class="input"><option value="item_group">An item group</option><option value="item">One item</option></select>
                    </div>
                    <div class="relative sm:col-span-4">
                        @if ($exScope === 'item')
                            <label for="ex-item" class="label">Item</label>
                            <input id="ex-item" type="search" wire:model.live.debounce.400ms="exItemSearch" class="input" autocomplete="off" placeholder="Code or name">
                            @if ($itemResults->isNotEmpty())
                                <ul class="absolute z-10 mt-1 max-h-60 w-full overflow-auto rounded-lg border border-slate-200 bg-white shadow-lg">
                                    @foreach ($itemResults as $found)
                                        <li wire:key="exi-{{ $found->id }}"><button type="button" wire:click="pickItem({{ $found->id }})" class="block min-h-10 w-full px-3 py-2 text-left text-sm hover:bg-slate-50">{{ $found->code }} – {{ $found->name }}</button></li>
                                    @endforeach
                                </ul>
                            @endif
                        @else
                            <label for="ex-group" class="label">Item group</label>
                            <select id="ex-group" wire:model="exGroup" class="input">
                                <option value="">Select…</option>
                                @foreach ($itemGroups as $group)<option value="{{ $group->id }}">{{ $group->name }} ({{ $group->code }})</option>@endforeach
                            </select>
                        @endif
                    </div>
                    <div class="sm:col-span-3">
                        <label for="ex-ledger" class="label">Account</label>
                        <select id="ex-ledger" wire:model="exLedger" class="input">
                            <option value="">Select…</option>
                            @foreach ($eligible[$exRule] ?? [] as $ledger)<option value="{{ $ledger->id }}">{{ $ledger->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="flex items-end sm:col-span-1"><button type="submit" class="btn-secondary w-full">Add</button></div>
                    @error('exception')<p class="error sm:col-span-12" role="alert">{{ $message }}</p>@enderror
                </form>
            @endif
        </div>
    </section>

    <section class="card" aria-labelledby="p-waiting">
        <div class="card-header">
            <h2 id="p-waiting" class="text-sm font-semibold text-slate-900">Not in the books yet</h2>
            <span class="flex items-center gap-3"><span class="text-xs text-slate-500">{{ $waitingRows->count() }}</span>
                @if ($canEdit && $saved && $waitingRows->isNotEmpty())<button type="button" wire:click="postAll" class="btn-secondary">Post all now</button>@endif</span>
        </div>
        <div class="card-body space-y-3">
            @error('waiting')<p class="error" role="alert">{{ $message }}</p>@enderror
            @if ($waitingRows->isEmpty())
                <p class="text-sm text-slate-600">{{ $saved ? 'Everything that should be in the books is there.' : 'Nothing is posted automatically until a start day is set.' }}</p>
            @else
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>What</th><th>Number</th><th>Date</th><th>Customer</th><th class="text-right">Amount (₹)</th><th>Why it is not in the books</th>@if ($canEdit)<th><span class="sr-only">Post</span></th>@endif</tr></thead>
                        <tbody>
                            @foreach ($waitingRows as $row)
                                <tr wire:key="w-{{ $row->kind }}-{{ $row->voucher_id ?? $row->id }}">
                                    <td>{{ ['invoice' => 'Invoice', 'return' => 'Return', 'cancel' => 'Cancelled invoice', 'unposted' => 'Voucher'][$row->kind] }}</td>
                                    <td class="font-mono text-xs">@if ($row->voucher_id && $seesVouchers)<a href="{{ route('accounts.vouchers.show', $row->voucher_id) }}" wire:navigate class="text-brand-700 hover:underline">{{ $row->number }}</a>@else{{ $row->number }}@endif</td>
                                    <td class="tabular-nums">{{ Format::date(substr((string) $row->on_date, 0, 10)) }}</td>
                                    <td>{{ $row->party }}</td>
                                    <td class="text-right tabular-nums">{{ Format::number($row->amount, 2) }}</td>
                                    <td class="text-sm text-slate-700">{{ $row->reason }}</td>
                                    @if ($canEdit)<td class="text-right"><button type="button" wire:click="postWaiting('{{ $row->kind }}', {{ $row->voucher_id ?? $row->id }})" class="btn-ghost min-h-7">Post now</button></td>@endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
</div>
