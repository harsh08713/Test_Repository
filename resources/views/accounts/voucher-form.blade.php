@php use App\Modules\Shared\Support\Format; $headed = $type->hasHead(); @endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('accounts.vouchers.index') }}" wire:navigate class="hover:text-brand-700">Vouchers</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $editing ? 'Change' : 'New' }} {{ strtolower($type->label()) }}{{ $type === \App\Modules\Accounting\Enums\VoucherType::Opening ? '' : ' voucher' }}</h1>
        <p class="mt-1 max-w-3xl text-sm text-slate-500">{{ $type->help() }}</p>
    </div>

    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    <form wire:submit="save" class="space-y-5" novalidate>
        <section class="card" aria-labelledby="v-head">
            <div class="card-header"><h2 id="v-head" class="text-sm font-semibold text-slate-900">Voucher</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="v-loc" class="label">Branch</label>
                    <select id="v-loc" wire:model="locationId" class="input" @disabled($editing)>
                        <option value="">Select…</option>
                        @foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                    @if ($editing) <p class="help">Fixed: the branch is part of the voucher’s number.</p> @endif
                    @error('location_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    @if ($type === \App\Modules\Accounting\Enums\VoucherType::Opening)
                        <span class="label">Dated</span>
                        <p class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">{{ $booksStart ? Format::date($booksStart).' — the day the books begin' : 'Open the first financial year first' }}</p>
                    @else
                        <label for="v-date" class="label">Date</label>
                        <input id="v-date" type="date" wire:model="voucherDate" max="{{ now()->toDateString() }}" class="input">
                    @endif
                    @error('voucher_date')<p class="error">{{ $message }}</p>@enderror
                </div>
                @if ($headed)
                    <div>
                        <label for="v-headacc" class="label">{{ $type->headLabel() }}</label>
                        <select id="v-headacc" wire:model.live="headLedgerId" class="input">
                            <option value="">Select…</option>
                            @foreach ($heads as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                        </select>
                        @error('head_ledger_id')<p class="error">{{ $message }}</p>@enderror
                    </div>
                @endif
                <div>
                    <label for="v-ref" class="label">Reference <span class="font-normal text-slate-500">(cheque no., UTR, bill no.)</span></label>
                    <input id="v-ref" type="text" wire:model="referenceNo" class="input" maxlength="60" autocomplete="off">
                    @error('reference_no')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="v-refdate" class="label">Reference date</label>
                    <input id="v-refdate" type="date" wire:model="referenceDate" class="input">
                    @error('reference_date')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="v-narr" class="label">Narration</label>
                    <textarea id="v-narr" rows="2" wire:model="narration" class="input" maxlength="1000"></textarea>
                    @error('narration')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="v-lines">
            <div class="card-header flex-wrap gap-2">
                <h2 id="v-lines" class="text-sm font-semibold text-slate-900">{{ $type->linesLabel() }}</h2>
                @if (count($rows) < $max) <button type="button" wire:click="addRow" class="btn-secondary btn-sm">Add a line</button> @endif
            </div>
            <div class="card-body space-y-3">
                @error('lines')<p class="error" role="alert">{{ $message }}</p>@enderror
                @foreach ($rows as $i => $row)
                    <div class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-12" wire:key="vl-{{ $row['key'] }}">
                        <div class="sm:col-span-4">
                            @if (($row['ledger_id'] ?? '') !== '')
                                <span class="label">Account</span>
                                <div class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm">
                                    <span class="truncate text-slate-900">{{ $row['ledger_label'] }}</span>
                                    <button type="button" wire:click="clearLedger({{ $i }})" class="min-h-7 shrink-0 text-xs text-brand-700 hover:underline">Change</button>
                                </div>
                            @else
                                <label for="vl{{ $i }}-s" class="label">Find an account</label>
                                <input id="vl{{ $i }}-s" type="search" wire:model.live.debounce.300ms="rows.{{ $i }}.search" class="input" autocomplete="off" placeholder="Name or code…">
                                @if (! empty($results[$i]))
                                    <ul class="mt-1 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                                        @foreach ($results[$i] as $hit)
                                            <li><button type="button" wire:click="pickLedger({{ $i }}, {{ $hit['id'] }})" class="block w-full px-3 py-1.5 text-left hover:bg-slate-50">{{ $hit['label'] }} <span class="text-xs text-slate-500">· {{ $hit['type'] }}</span></button></li>
                                        @endforeach
                                    </ul>
                                @endif
                            @endif
                            @error("lines.$i.ledger_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        @if ($headed)
                            <div class="sm:col-span-2">
                                <label for="vl{{ $i }}-a" class="label">Amount (₹)</label>
                                <input id="vl{{ $i }}-a" type="text" inputmode="decimal" wire:model.live.debounce.500ms="rows.{{ $i }}.amount" class="input text-right tabular-nums" autocomplete="off">
                                @error("lines.$i.amount")<p class="error">{{ $message }}</p>@enderror
                            </div>
                        @else
                            <div class="sm:col-span-2">
                                <label for="vl{{ $i }}-d" class="label">Debit (₹)</label>
                                <input id="vl{{ $i }}-d" type="text" inputmode="decimal" wire:model.live.debounce.500ms="rows.{{ $i }}.debit" class="input text-right tabular-nums" autocomplete="off">
                                @error("lines.$i.debit")<p class="error">{{ $message }}</p>@enderror
                            </div>
                            <div class="sm:col-span-2">
                                <label for="vl{{ $i }}-c" class="label">Credit (₹)</label>
                                <input id="vl{{ $i }}-c" type="text" inputmode="decimal" wire:model.live.debounce.500ms="rows.{{ $i }}.credit" class="input text-right tabular-nums" autocomplete="off">
                            </div>
                        @endif
                        <div class="{{ $headed ? 'sm:col-span-2' : 'sm:col-span-1' }}">
                            <label for="vl{{ $i }}-cc" class="label">Cost centre</label>
                            <select id="vl{{ $i }}-cc" wire:model="rows.{{ $i }}.cost_center_id" class="input">
                                <option value="">—</option>
                                @foreach ($costCenters as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                            </select>
                            @error("lines.$i.cost_center_id")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="{{ $headed ? 'sm:col-span-3' : 'sm:col-span-2' }}">
                            <label for="vl{{ $i }}-n" class="label">Note</label>
                            <input id="vl{{ $i }}-n" type="text" wire:model="rows.{{ $i }}.narration" class="input" maxlength="300" autocomplete="off">
                            @error("lines.$i.narration")<p class="error">{{ $message }}</p>@enderror
                        </div>
                        <div class="flex items-end sm:col-span-1">
                            @if (count($rows) > 1) <button type="button" wire:click="removeRow({{ $i }})" class="btn-ghost btn-sm text-rose-600">Remove</button> @endif
                        </div>
                        @if (isset($billing[$i]))
                            @php
                                $bp = $billing[$i];
                                $mode = (string) ($row['bill_mode'] ?? '');
                                $quick = in_array($type, [\App\Modules\Accounting\Enums\VoucherType::Payment, \App\Modules\Accounting\Enums\VoucherType::Receipt], true);
                                $who = $bp['side'] === 'receivable' ? 'the customer' : 'the supplier';
                            @endphp
                            <div class="rounded-md bg-slate-50 p-3 text-sm sm:col-span-12" wire:key="vb-{{ $row['key'] }}">
                                @if ($bp['role'] === 'charge')
                                    <div class="grid gap-3 sm:grid-cols-4">
                                        <div>
                                            <label for="vb{{ $i }}-m" class="label">Bill</label>
                                            <select id="vb{{ $i }}-m" wire:model.live="rows.{{ $i }}.bill_mode" class="input">
                                                <option value="">Not bill by bill</option>
                                                <option value="new">A new bill {{ $bp['side'] === 'receivable' ? 'the customer owes' : 'we owe the supplier' }}</option>
                                            </select>
                                            @error("lines.$i.bill_mode")<p class="error">{{ $message }}</p>@enderror
                                        </div>
                                        @if ($mode === 'new')
                                            <div>
                                                <label for="vb{{ $i }}-r" class="label">Bill number</label>
                                                <input id="vb{{ $i }}-r" type="text" wire:model="rows.{{ $i }}.bill_reference" class="input" maxlength="60" autocomplete="off" placeholder="{{ $referenceNo !== '' ? $referenceNo : 'The voucher’s number' }}">
                                                @error("lines.$i.bill_reference")<p class="error">{{ $message }}</p>@enderror
                                            </div>
                                            <div>
                                                <label for="vb{{ $i }}-d" class="label">Bill date</label>
                                                <input id="vb{{ $i }}-d" type="date" wire:model="rows.{{ $i }}.bill_date" class="input">
                                                <p class="help">Empty: the voucher’s date.</p>
                                                @error("lines.$i.bill_date")<p class="error">{{ $message }}</p>@enderror
                                            </div>
                                            <div>
                                                <label for="vb{{ $i }}-u" class="label">Due on</label>
                                                <input id="vb{{ $i }}-u" type="date" wire:model="rows.{{ $i }}.bill_due_date" class="input">
                                                <p class="help">Empty: the bill date plus {{ $who }}’s credit days.</p>
                                                @error("lines.$i.bill_due_date")<p class="error">{{ $message }}</p>@enderror
                                            </div>
                                        @else
                                            <p class="self-end text-xs text-slate-500 sm:col-span-3">Leave it so when the bill exists already (a sales invoice makes its own bill) or the amount is not collected bill by bill. Choose <em>a new bill</em> for a purchase bill, an opening bill or a charge {{ $who }} is to pay.</p>
                                        @endif
                                    </div>
                                @else
                                    <div class="grid gap-3 sm:grid-cols-4">
                                        <div>
                                            <label for="vb{{ $i }}-m" class="label">Against bills</label>
                                            <select id="vb{{ $i }}-m" wire:model.live="rows.{{ $i }}.bill_mode" class="input">
                                                @if ($type === \App\Modules\Accounting\Enums\VoucherType::Opening)
                                                    <option value="">On account (an advance)</option>
                                                @else
                                                    <option value="">{{ $quick ? 'Oldest bills first' : 'On account' }}</option>
                                                    <option value="named">The bills I choose</option>
                                                    <option value="{{ $quick ? 'on_account' : 'oldest' }}">{{ $quick ? 'On account (an advance)' : 'Oldest bills first' }}</option>
                                                @endif
                                            </select>
                                            @error("lines.$i.bill_mode")<p class="error">{{ $message }}</p>@enderror
                                        </div>
                                        <p class="self-end text-xs text-slate-500 sm:col-span-3">
                                            @if ($mode === 'named') Enter how much goes against each bill; anything left over stays on account.
                                            @elseif ($mode === 'on_account' || ($mode === '' && ! $quick)) Not set against any bill yet: it can be set against bills later from the party’s outstanding page.
                                            @else Set against {{ $who }}’s oldest open bills when it is posted; anything left over stays on account.
                                            @endif
                                        </p>
                                    </div>
                                    @if ($mode === 'named')
                                        <div class="mt-3">
                                            @if ($bp['bills'] === [])
                                                <p class="text-slate-500">{{ ucfirst($who) }} has no open bills at your branches.</p>
                                            @else
                                                <div class="mb-2 flex justify-end"><button type="button" wire:click="fillOldest({{ $i }})" class="btn-secondary btn-sm">Fill oldest first</button></div>
                                                <div class="table-wrap">
                                                    <table class="data-table">
                                                        <thead><tr><th>Bill</th><th>Dated</th><th>Due</th><th class="text-right">Due now (₹)</th><th class="text-right">Can take (₹)</th><th class="text-right">This line (₹)</th></tr></thead>
                                                        <tbody>
                                                            @foreach ($bp['bills'] as $bill)
                                                                <tr wire:key="vb{{ $row['key'] }}-{{ $bill['id'] }}">
                                                                    <td class="font-mono text-xs">{{ $bill['number'] }}</td>
                                                                    <td class="tabular-nums">{{ Format::date($bill['date']) }}</td>
                                                                    <td class="tabular-nums {{ $bill['overdue'] ? 'text-rose-700' : '' }}">{{ Format::date($bill['due']) }}</td>
                                                                    <td class="text-right tabular-nums">{{ Format::number($bill['outstanding'], 2) }}</td>
                                                                    <td class="text-right tabular-nums">{{ Format::number($bill['available'], 2) }}</td>
                                                                    <td class="text-right">
                                                                        <label for="vb{{ $i }}-b{{ $bill['id'] }}" class="sr-only">Against {{ $bill['number'] }}</label>
                                                                        <input id="vb{{ $i }}-b{{ $bill['id'] }}" type="text" inputmode="decimal" wire:model="rows.{{ $i }}.bills.{{ $bill['id'] }}" class="input w-32 text-right tabular-nums" autocomplete="off">
                                                                    </td>
                                                                </tr>
                                                            @endforeach
                                                        </tbody>
                                                    </table>
                                                </div>
                                            @endif
                                            @error("lines.$i.bills")<p class="error" role="alert">{{ $message }}</p>@enderror
                                        </div>
                                    @endif
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="flex flex-wrap items-center justify-end gap-x-6 gap-y-1 border-t border-slate-100 px-5 py-3 text-sm" aria-live="polite">
                @if ($headed)
                    <span class="text-slate-600">{{ $type === \App\Modules\Accounting\Enums\VoucherType::Receipt ? 'Received' : 'Moved out' }}: <span class="font-semibold tabular-nums text-slate-900">₹ {{ Format::number($totals['debit'], 2) }}</span></span>
                @else
                    <span class="text-slate-600">Debits <span class="font-semibold tabular-nums text-slate-900">₹ {{ Format::number($totals['debit'], 2) }}</span></span>
                    <span class="text-slate-600">Credits <span class="font-semibold tabular-nums text-slate-900">₹ {{ Format::number($totals['credit'], 2) }}</span></span>
                    @if (bccomp($totals['difference'], '0', 2) !== 0)
                        <span class="font-medium text-rose-700">Difference ₹ {{ Format::number(ltrim($totals['difference'], '-'), 2) }}</span>
                    @else
                        <span class="font-medium text-emerald-700">Balanced</span>
                    @endif
                @endif
            </div>
        </section>

        <div class="flex justify-end gap-3">
            <a href="{{ $editing ? route('accounts.vouchers.show', $voucherId) : route('accounts.vouchers.index') }}" wire:navigate class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="save">Save as draft</button>
        </div>
    </form>
</div>
