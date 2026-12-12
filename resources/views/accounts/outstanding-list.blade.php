@php use App\Modules\Shared\Support\Format; $receivable = $sideNow === 'receivable'; @endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-semibold text-slate-900">Outstanding</h1>
            <p class="mt-1 text-sm text-slate-500">{{ $receivable ? 'What customers owe us, bill by bill: sales invoices and opening bills less what was received against them.' : 'What we owe suppliers, bill by bill: purchase bills and opening bills less what was paid against them.' }} Money not yet set against a bill is shown on account. As on {{ Format::date($onDate) }}, at your branches.</p>
        </div>
    </div>

    <x-status />

    @if ($seesPayables)
        <div class="flex gap-2" role="tablist" aria-label="Side">
            <button type="button" role="tab" aria-selected="{{ $receivable ? 'true' : 'false' }}" wire:click="$set('side', 'receivable')" class="{{ $receivable ? 'btn-primary' : 'btn-secondary' }} btn-sm">Customers owe us</button>
            <button type="button" role="tab" aria-selected="{{ $receivable ? 'false' : 'true' }}" wire:click="$set('side', 'payable')" class="{{ $receivable ? 'btn-secondary' : 'btn-primary' }} btn-sm">We owe suppliers</button>
        </div>
    @endif

    <div class="grid gap-3 sm:grid-cols-4">
        <div class="card p-4"><p class="text-xs text-slate-500">Outstanding</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">₹ {{ Format::number($totals['outstanding'], 2) }}</p></div>
        <div class="card p-4"><p class="text-xs text-slate-500">Of which overdue</p><p class="mt-1 text-xl font-semibold tabular-nums {{ bccomp($totals['overdue'], '0', 2) > 0 ? 'text-rose-700' : 'text-slate-900' }}">₹ {{ Format::number($totals['overdue'], 2) }}</p></div>
        <div class="card p-4"><p class="text-xs text-slate-500">On account</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">₹ {{ Format::number($totals['on_account'], 2) }}</p></div>
        <div class="card p-4"><p class="text-xs text-slate-500">Net</p><p class="mt-1 text-xl font-semibold tabular-nums text-slate-900">₹ {{ Format::number($totals['net'], 2) }}</p></div>
    </div>

    <div class="card">
        <div class="card-header flex-wrap">
            <x-filters :values="[$branch, $person, $city, $asOn, $overdueOnly ? '1' : '']" id="outstanding-filters">
                <x-slot:primary>
                    <label for="os-search" class="sr-only">Search</label>
                    <input id="os-search" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ $receivable ? 'Customer' : 'Supplier' }} or bill number…" class="input max-w-xs">
                </x-slot:primary>

                <label for="os-branch" class="sr-only">Branch</label>
                <select id="os-branch" wire:model.live="branch" class="input w-44">
                    <option value="">All my branches</option>
                    @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                </select>
                @if ($receivable)
                    <label for="os-person" class="sr-only">Salesperson</label>
                    <select id="os-person" wire:model.live="person" class="input w-44">
                        <option value="">Every salesperson</option>
                        @foreach ($people as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                @endif
                <label for="os-city" class="sr-only">City</label>
                <select id="os-city" wire:model.live="city" class="input w-40">
                    <option value="">Every city</option>
                    @foreach ($cities as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach
                </select>
                <label for="os-on" class="sr-only">As on</label>
                <input id="os-on" type="date" wire:model.live="asOn" max="{{ now()->toDateString() }}" class="input w-40" aria-label="As on">
                <label class="inline-flex min-h-7 items-center gap-2 text-sm text-slate-700"><input type="checkbox" wire:model.live="overdueOnly" class="rounded border-slate-300"> Overdue only</label>
            </x-filters>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>{{ $receivable ? 'Customer' : 'Supplier' }}</th>
                        <th>City</th>
                        <th class="text-right">Bills</th>
                        @foreach ($buckets as $label)<th class="text-right">{{ $label }} (₹)</th>@endforeach
                        <th class="text-right">On account (₹)</th>
                        <th class="text-right">Net (₹)</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($parties as $p)
                        <tr wire:key="os-{{ $p->ledger_id }}">
                            <td><a href="{{ route('accounts.outstanding.show', $p->ledger_id) }}" wire:navigate class="font-medium text-brand-700 hover:underline">{{ $p->party }}</a> <span class="block text-xs text-slate-500">{{ $p->party_code }}</span></td>
                            <td>{{ $p->city ?? '—' }}</td>
                            <td class="text-right tabular-nums">{{ $p->bills }}</td>
                            @foreach ($buckets as $key => $label)
                                <td class="text-right tabular-nums {{ $key !== 'not_due' && bccomp($p->{$key}, '0', 2) > 0 ? 'text-rose-700' : '' }}">{{ bccomp($p->{$key}, '0', 2) !== 0 ? Format::number($p->{$key}, 2) : '' }}</td>
                            @endforeach
                            <td class="text-right tabular-nums">{{ bccomp($p->on_account, '0', 2) !== 0 ? Format::number($p->on_account, 2) : '' }}</td>
                            <td class="text-right font-semibold tabular-nums">{{ Format::number($p->net, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ 5 + count($buckets) }}" class="py-10 text-center text-slate-500">Nothing outstanding to show.</td></tr>
                    @endforelse
                </tbody>
                @if ($parties->total() > 0)
                    <tfoot>
                        <tr class="font-semibold">
                            <td colspan="3" class="text-right">Total</td>
                            @foreach ($buckets as $key => $label)<td class="text-right tabular-nums">{{ Format::number($totals[$key], 2) }}</td>@endforeach
                            <td class="text-right tabular-nums">{{ Format::number($totals['on_account'], 2) }}</td>
                            <td class="text-right tabular-nums">{{ Format::number($totals['net'], 2) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        @if ($parties->hasPages())<div class="border-t border-slate-200 px-5 py-3">{{ $parties->links() }}</div>@endif
    </div>
</div>
