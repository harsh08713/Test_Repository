@php
    use App\Modules\Shared\Support\Format;

    $order = old('sales_order_id', $preset['sales_order_id']);
    $invoice = old('sales_invoice_id', $preset['sales_invoice_id']);
@endphp
<x-portal-layout title="Raise a ticket">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('portal.tickets.index') }}" class="hover:text-brand-700">Support</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">Raise a ticket</h1>
        <p class="mt-1 text-sm text-slate-600">Tell us what is wrong or what you need. Our support team replies here.</p>
    </div>

    <form method="POST" action="{{ route('portal.tickets.store') }}" class="card card-body grid gap-4 sm:grid-cols-2" novalidate>
        @csrf
        <div>
            <label for="t-category" class="label">What is it about?</label>
            <select id="t-category" name="category_id" class="input" required>
                <option value="">Choose…</option>
                @foreach ($categories as $c)
                    <option value="{{ $c->id }}" @selected((string) old('category_id') === (string) $c->id)>{{ $c->name }}</option>
                @endforeach
            </select>
            @error('category_id')<p class="error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="t-subject" class="label">Title</label>
            <input id="t-subject" name="subject" type="text" value="{{ old('subject') }}" maxlength="200" class="input" required>
            @error('subject')<p class="error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="t-order" class="label">Order (optional)</label>
            <select id="t-order" name="sales_order_id" class="input">
                <option value="">None</option>
                @foreach ($orders as $o)
                    <option value="{{ $o->id }}" @selected((string) $order === (string) $o->id)>{{ $o->so_number }} · {{ Format::date($o->order_date) }}</option>
                @endforeach
            </select>
            @error('sales_order_id')<p class="error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="t-invoice" class="label">Invoice (optional)</label>
            <select id="t-invoice" name="sales_invoice_id" class="input">
                <option value="">None</option>
                @foreach ($invoices as $i)
                    <option value="{{ $i->id }}" @selected((string) $invoice === (string) $i->id)>{{ $i->invoice_number }} · {{ Format::date($i->invoice_date) }}</option>
                @endforeach
            </select>
            @error('sales_invoice_id')<p class="error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="sm:col-span-2">
            <label for="t-description" class="label">What happened?</label>
            <textarea id="t-description" name="description" rows="6" maxlength="10000" class="input" required>{{ old('description') }}</textarea>
            @error('description')<p class="error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="flex justify-end gap-2 sm:col-span-2">
            <a href="{{ route('portal.tickets.index') }}" class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary">Raise the ticket</button>
        </div>
    </form>
</x-portal-layout>
