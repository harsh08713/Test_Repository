{{-- The vouchers that put a sales document in the books (automatic posting, A3). $books holds only vouchers the person may open. --}}
@if ($books->isNotEmpty())
    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700" data-in-books>
        <span class="font-medium text-slate-900">In the books:</span>
        @foreach ($books as $v)
            <span>
                <a href="{{ route('accounts.vouchers.show', $v->id) }}" wire:navigate class="font-mono text-xs font-medium text-brand-700 hover:underline">{{ $v->voucher_number }}</a>
                <span class="text-slate-500">{{ $v->voucher_type->label() }} · {{ $v->stateLabel() }}</span>
            </span>
        @endforeach
    </div>
@endif
