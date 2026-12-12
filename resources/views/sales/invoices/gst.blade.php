@php
    $when = fn ($d) => $d ? $d->format('d-m-Y H:i') : '—';
    $stateBadge = ['prepared' => 'bg-amber-100 text-amber-800', 'registered' => 'bg-emerald-100 text-emerald-800', 'cancelled' => 'bg-slate-100 text-slate-500'];
@endphp
<div class="mx-auto max-w-4xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('sales.invoices.show', $invoice) }}" wire:navigate class="hover:text-brand-700">Invoice {{ $invoice->invoice_number }}</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">GST e-invoice and e-way bill</h1>
        <p class="mt-1 text-sm text-slate-500">The files the government portals take, made from this invoice exactly as it was issued, and what the portals answered. There is no connection to the portals yet: download the file, upload it on the portal, and record the number it gives back here.</p>
    </div>

    <x-status />
    @error('workflow')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    {{-- ---- e-invoice ---- --}}
    <section class="card" aria-labelledby="gst-ei">
        <div class="card-header">
            <h2 id="gst-ei" class="text-sm font-semibold text-slate-900">E-invoice (IRN)</h2>
            @if ($liveEinvoice)<span class="badge {{ $stateBadge[$liveEinvoice->state] }}">{{ $states[$liveEinvoice->state] }}</span>@endif
        </div>
        <div class="card-body space-y-3 text-sm">
            @if ($liveEinvoice && $liveEinvoice->state === 'registered')
                <dl class="grid gap-3 sm:grid-cols-3">
                    <div class="sm:col-span-3"><dt class="text-xs text-slate-500">IRN</dt><dd class="break-all font-mono text-slate-900">{{ $liveEinvoice->irn }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Acknowledgement</dt><dd class="font-mono text-slate-900">{{ $liveEinvoice->ack_no }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Acknowledged on</dt><dd class="tabular-nums text-slate-900">{{ $when($liveEinvoice->ack_date) }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Recorded by</dt><dd class="text-slate-900">{{ $liveEinvoice->registrar?->name }}</dd></div>
                    <div class="sm:col-span-3"><dt class="text-xs text-slate-500">Signed QR code</dt><dd class="text-slate-900">{{ $liveEinvoice->signed_qr ? 'Recorded — printed on the invoice PDF.' : 'Not recorded: the invoice PDF shows the IRN without the QR code.' }}</dd></div>
                </dl>
                @if ($canFile && $liveEinvoice->signed_qr === null)
                    <form wire:submit="recordSignedQr" class="space-y-2 rounded-lg border border-slate-200 p-3">
                        <label for="gst-qr-later" class="label">Signed QR code from the portal</label>
                        <textarea id="gst-qr-later" wire:model="signedQr" rows="3" class="input font-mono text-xs" maxlength="4000" spellcheck="false"></textarea>
                        @error('signed_qr')<p class="error">{{ $message }}</p>@enderror
                        <div class="flex justify-end"><button type="submit" class="btn-primary">Record the QR code</button></div>
                    </form>
                @endif
            @else
                @if ($einvoiceCheck['problems'] !== [])
                    <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-900" role="alert">
                        <p class="font-medium">Not ready for the e-invoice portal:</p>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5">@foreach ($einvoiceCheck['problems'] as $p)<li>{{ $p }}</li>@endforeach</ul>
                    </div>
                @else
                    <p class="text-emerald-700">Ready: the invoice has everything the e-invoice portal asks for.</p>
                @endif
                @foreach ($einvoiceCheck['notes'] as $note)<p class="text-xs text-slate-600">{{ $note }}</p>@endforeach
                @error('problems')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-rose-700" role="alert"><ul class="list-disc pl-5">@foreach ($errors->get('problems') as $p)<li>{{ $p }}</li>@endforeach</ul></div>@enderror

                @if ($canFile)
                    <div class="flex flex-wrap gap-2">
                        <button type="button" wire:click="prepareEinvoice" class="btn-primary" @disabled($einvoiceCheck['problems'] !== [])>{{ $liveEinvoice ? 'Make the file again' : 'Make the e-invoice file' }}</button>
                        @if ($liveEinvoice)<a href="{{ route('sales.gst-documents.download', $liveEinvoice->id) }}" class="btn-secondary">Download the JSON file</a>@endif
                    </div>

                    @if ($liveEinvoice)
                        <form wire:submit="registerEinvoice" class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-3">
                            <p class="text-xs text-slate-600 sm:col-span-3">After uploading, record what the portal gave back.</p>
                            <div class="sm:col-span-3">
                                <label for="gst-irn" class="label">IRN</label>
                                <input id="gst-irn" type="text" wire:model="irn" class="input font-mono" maxlength="64" autocomplete="off" spellcheck="false">
                                @error('irn')<p class="error">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="gst-ack" class="label">Acknowledgement no.</label>
                                <input id="gst-ack" type="text" inputmode="numeric" wire:model="ackNo" class="input font-mono" maxlength="20" autocomplete="off">
                                @error('ack_no')<p class="error">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="gst-ackdate" class="label">Acknowledgement date</label>
                                <input id="gst-ackdate" type="datetime-local" wire:model="ackDate" class="input">
                                @error('ack_date')<p class="error">{{ $message }}</p>@enderror
                            </div>
                            <div class="flex items-end"><button type="submit" class="btn-primary w-full">Record the IRN</button></div>
                            <div class="sm:col-span-3">
                                <label for="gst-qr" class="label">Signed QR code <span class="font-normal text-slate-500">(optional — the long text the portal gives with the IRN; it is printed on the invoice as a QR code)</span></label>
                                <textarea id="gst-qr" wire:model="signedQr" rows="3" class="input font-mono text-xs" maxlength="4000" spellcheck="false"></textarea>
                                @error('signed_qr')<p class="error">{{ $message }}</p>@enderror
                                <p class="mt-1 text-xs text-slate-500">It is checked to name this IRN, this invoice number and your GSTIN. Its digital signature is not checked here.</p>
                            </div>
                        </form>
                    @endif
                @endif
            @endif
            @if ($canFile && $liveEinvoice)<button type="button" wire:click="askToCancel('einvoice')" class="text-xs font-medium text-rose-700 hover:underline">{{ $liveEinvoice->state === 'registered' ? 'Record that the IRN was cancelled on the portal' : 'Discard this file' }}</button>@endif
        </div>
    </section>

    {{-- ---- e-way bill ---- --}}
    <section class="card" aria-labelledby="gst-ewb">
        <div class="card-header">
            <h2 id="gst-ewb" class="text-sm font-semibold text-slate-900">E-way bill</h2>
            @if ($liveEwaybill)<span class="badge {{ $stateBadge[$liveEwaybill->state] }}">{{ $states[$liveEwaybill->state] }}</span>@endif
        </div>
        <div class="card-body space-y-3 text-sm">
            @if ($liveEwaybill && $liveEwaybill->state === 'registered')
                <dl class="grid gap-3 sm:grid-cols-3">
                    <div><dt class="text-xs text-slate-500">E-way bill no.</dt><dd class="font-mono text-slate-900">{{ $liveEwaybill->ewb_no }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Generated on</dt><dd class="tabular-nums text-slate-900">{{ $when($liveEwaybill->ewb_date) }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Valid until</dt><dd class="tabular-nums text-slate-900">{{ $when($liveEwaybill->valid_until) }}</dd></div>
                </dl>
            @else
                @if ($canFile)
                    <div class="grid gap-3 sm:grid-cols-3">
                        <div>
                            <label for="ewb-mode" class="label">Goods travel by</label>
                            <select id="ewb-mode" wire:model.live="mode" class="input">@foreach ($modes as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                        </div>
                        <div>
                            <label for="ewb-km" class="label">Distance (km)</label>
                            <input id="ewb-km" type="text" inputmode="numeric" wire:model.live.debounce.500ms="distance" class="input" placeholder="Blank: worked out by the portal">
                        </div>
                        <div>
                            <label for="ewb-veh" class="label">Vehicle no.</label>
                            <input id="ewb-veh" type="text" wire:model.live.debounce.500ms="vehicleNo" class="input font-mono" placeholder="GJ01AB1234" autocomplete="off">
                        </div>
                        <div>
                            <label for="ewb-tid" class="label">Transporter ID <span class="font-normal text-slate-500">(optional)</span></label>
                            <input id="ewb-tid" type="text" wire:model.live.debounce.500ms="transporterId" class="input font-mono" maxlength="15" autocomplete="off">
                        </div>
                        <div>
                            <label for="ewb-tname" class="label">Transporter name <span class="font-normal text-slate-500">(optional)</span></label>
                            <input id="ewb-tname" type="text" wire:model="transporterName" class="input" maxlength="100" autocomplete="off">
                        </div>
                        @if ($mode !== '1')
                            <div>
                                <label for="ewb-doc" class="label">Transport document no. and date</label>
                                <div class="flex gap-2"><input id="ewb-doc" type="text" wire:model.live.debounce.500ms="transportDocNo" class="input" maxlength="15"><input aria-label="Transport document date" type="date" wire:model.live="transportDocDate" class="input"></div>
                            </div>
                        @endif
                    </div>
                @endif

                @if ($ewaybillCheck['problems'] !== [])
                    <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-900" role="alert">
                        <p class="font-medium">Not ready for the e-way bill portal:</p>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5">@foreach ($ewaybillCheck['problems'] as $p)<li>{{ $p }}</li>@endforeach</ul>
                    </div>
                @else
                    <p class="text-emerald-700">Ready: the invoice and the transport details have everything the e-way bill portal asks for.</p>
                @endif
                @foreach ($ewaybillCheck['notes'] as $note)<p class="text-xs text-slate-600">{{ $note }}</p>@endforeach

                @if ($canFile)
                    <div class="flex flex-wrap gap-2">
                        <button type="button" wire:click="prepareEwaybill" class="btn-primary" @disabled($ewaybillCheck['problems'] !== [])>{{ $liveEwaybill ? 'Make the file again' : 'Make the e-way bill file' }}</button>
                        @if ($liveEwaybill)<a href="{{ route('sales.gst-documents.download', $liveEwaybill->id) }}" class="btn-secondary">Download the JSON file</a>@endif
                    </div>

                    @if ($liveEwaybill)
                        <form wire:submit="registerEwaybill" class="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-4">
                            <div>
                                <label for="ewb-no" class="label">E-way bill no.</label>
                                <input id="ewb-no" type="text" inputmode="numeric" wire:model="ewbNo" class="input font-mono" maxlength="14" autocomplete="off">
                                @error('ewb_no')<p class="error">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="ewb-date" class="label">Generated on</label>
                                <input id="ewb-date" type="datetime-local" wire:model="ewbDate" class="input">
                                @error('ewb_date')<p class="error">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="ewb-valid" class="label">Valid until</label>
                                <input id="ewb-valid" type="datetime-local" wire:model="validUntil" class="input">
                                @error('valid_until')<p class="error">{{ $message }}</p>@enderror
                            </div>
                            <div class="flex items-end"><button type="submit" class="btn-primary w-full">Record the number</button></div>
                        </form>
                    @endif
                @endif
            @endif
            @if ($canFile && $liveEwaybill)<button type="button" wire:click="askToCancel('ewaybill')" class="text-xs font-medium text-rose-700 hover:underline">{{ $liveEwaybill->state === 'registered' ? 'Record that the e-way bill was cancelled on the portal' : 'Discard this file' }}</button>@endif
        </div>
    </section>

    @if ($documents->isNotEmpty())
        <section class="card" aria-labelledby="gst-hist">
            <div class="card-header"><h2 id="gst-hist" class="text-sm font-semibold text-slate-900">History</h2></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($documents as $d)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-2" wire:key="gd-{{ $d->id }}">
                        <span class="text-slate-800">{{ $kinds[$d->kind] }} · file made {{ $when($d->prepared_at) }} by {{ $d->preparer?->name }}@if ($d->cancel_reason) · cancelled: {{ $d->cancel_reason }}@endif</span>
                        <span class="badge {{ $stateBadge[$d->state] }}">{{ $states[$d->state] }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($cancelKind !== '')
        <div class="fixed inset-0 z-40 flex items-center justify-center bg-slate-900/40 p-4" role="dialog" aria-modal="true" aria-labelledby="gst-cancel">
            <div class="card w-full max-w-lg">
                <div class="card-header"><h2 id="gst-cancel" class="text-sm font-semibold text-slate-900">Cancel the {{ strtolower($kinds[$cancelKind]) }}</h2></div>
                <div class="card-body space-y-3 text-sm">
                    <p class="text-slate-600">This only records it here. A registered IRN is cancelled on the e-invoice portal (within 24 hours of registering it), an e-way bill on the e-way bill portal. A new file can then be made.</p>
                    <div>
                        <label for="gst-reason" class="label">Why</label>
                        <textarea id="gst-reason" wire:model="cancelReason" rows="2" class="input"></textarea>
                        @error('cancelReason')<p class="error">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="flex justify-end gap-2 border-t border-slate-100 px-5 py-3">
                    <button type="button" wire:click="keepDocument" class="btn-ghost">Back</button>
                    <button type="button" wire:click="cancelDocument" class="btn-primary">Cancel it</button>
                </div>
            </div>
        </div>
    @endif
</div>
