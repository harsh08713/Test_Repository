<div class="mx-auto max-w-4xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('support.tickets.index') }}" wire:navigate class="hover:text-brand-700">Support tickets</a>@if ($editingNumber) › {{ $editingNumber }}@endif</p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $editingNumber ? 'Change ticket '.$editingNumber : 'New support ticket' }}</h1>
    </div>

    @error('form')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    <form wire:submit="save" class="space-y-5" novalidate>
        <section class="card" aria-labelledby="tf-who">
            <div class="card-header"><h2 id="tf-who" class="text-sm font-semibold text-slate-900">Customer</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2">
                @unless ($editingNumber)
                    <div>
                        <label for="tf-branch" class="label">Branch</label>
                        <select id="tf-branch" wire:model.live="t.location_id" class="input"><option value="">Choose…</option>@foreach ($branches as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                        @error('t.location_id')<p class="error">{{ $message }}</p>@enderror
                    </div>
                @endunless
                <div>
                    <label for="tf-find" class="label">Find the customer</label>
                    <input id="tf-find" type="search" wire:model.live.debounce.400ms="customerSearch" class="input" placeholder="Name, code or GSTIN" autocomplete="off">
                </div>
                <div class="sm:col-span-2">
                    <label for="tf-customer" class="label">Customer</label>
                    <select id="tf-customer" wire:model.live="t.customer_ledger_id" class="input"><option value="">Choose…</option>@foreach ($customers as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                    @error('t.customer_ledger_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tf-cname" class="label">Contact person <span class="font-normal text-slate-500">(optional)</span></label>
                    <input id="tf-cname" type="text" wire:model="t.contact_name" maxlength="150" class="input">
                </div>
                <div>
                    <label for="tf-cphone" class="label">Phone <span class="font-normal text-slate-500">(blank: the customer’s)</span></label>
                    <input id="tf-cphone" type="tel" wire:model="t.contact_phone" maxlength="20" class="input">
                    @error('t.contact_phone')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tf-cmail" class="label">E-mail <span class="font-normal text-slate-500">(blank: the customer’s)</span></label>
                    <input id="tf-cmail" type="email" wire:model="t.contact_email" maxlength="150" class="input">
                    @error('t.contact_email')<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        </section>

        <section class="card" aria-labelledby="tf-what">
            <div class="card-header"><h2 id="tf-what" class="text-sm font-semibold text-slate-900">What it is about</h2></div>
            <div class="card-body grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="tf-cat" class="label">Category</label>
                    <select id="tf-cat" wire:model.live="t.category_id" class="input"><option value="">Choose…</option>@foreach ($categories as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                    @error('t.category_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tf-prio" class="label">Priority</label>
                    <select id="tf-prio" wire:model="t.priority" class="input"><option value="">The category’s</option>@foreach ($priorities as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                    @error('t.priority')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="tf-subject" class="label">Subject</label>
                    <input id="tf-subject" type="text" wire:model="t.subject" maxlength="200" class="input">
                    @error('t.subject')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="tf-desc" class="label">What the customer reported</label>
                    <textarea id="tf-desc" wire:model="t.description" rows="5" class="input"></textarea>
                    @error('t.description')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tf-order" class="label">Sales order <span class="font-normal text-slate-500">(optional)</span></label>
                    <select id="tf-order" wire:model="t.sales_order_id" class="input"><option value="">None</option>@foreach ($orders as $id => $number)<option value="{{ $id }}">{{ $number }}</option>@endforeach</select>
                    @error('t.sales_order_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="tf-invoice" class="label">Invoice <span class="font-normal text-slate-500">(optional)</span></label>
                    <select id="tf-invoice" wire:model="t.sales_invoice_id" class="input"><option value="">None</option>@foreach ($invoices as $id => $number)<option value="{{ $id }}">{{ $number }}</option>@endforeach</select>
                    @error('t.sales_invoice_id')<p class="error">{{ $message }}</p>@enderror
                </div>
                @if ($leads !== [])
                    <div>
                        <label for="tf-lead" class="label">Enquiry <span class="font-normal text-slate-500">(optional)</span></label>
                        <select id="tf-lead" wire:model="t.lead_id" class="input"><option value="">None</option>@foreach ($leads as $id => $number)<option value="{{ $id }}">{{ $number }}</option>@endforeach</select>
                        @error('t.lead_id')<p class="error">{{ $message }}</p>@enderror
                    </div>
                @endif
                @unless ($editingNumber)
                    @if ($canAssign)
                        <div>
                            <label for="tf-owner" class="label">Give it to</label>
                            <select id="tf-owner" wire:model="t.owner_id" class="input"><option value="">Nobody yet (the queue)</option>@foreach ($owners as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                            @error('t.owner_id')<p class="error">{{ $message }}</p>@enderror
                        </div>
                    @else
                        <label class="flex items-center gap-2 self-end text-sm text-slate-700"><input type="checkbox" wire:model="takeIt" class="size-4 rounded border-slate-300"> I’ll take it myself (else it waits in the queue)</label>
                    @endif
                @endunless
            </div>
        </section>

        <div class="flex justify-end gap-2">
            <a href="{{ $ticketId ? route('support.tickets.show', $ticketId) : route('support.tickets.index') }}" wire:navigate class="btn-ghost">Cancel</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">{{ $editingNumber ? 'Save' : 'Raise the ticket' }}</button>
        </div>
    </form>
</div>
