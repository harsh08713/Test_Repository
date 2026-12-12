<form method="POST" action="{{ route('context.switch') }}" @class(['flex min-w-0', 'flex-col items-stretch gap-2' => $stacked, 'items-center gap-2' => ! $stacked])>
    @csrf
    @if ($companies->count() > 1)
        <label class="sr-only" for="{{ $prefix }}-company">Company</label>
        <select id="{{ $prefix }}-company" name="company_id" onchange="this.form.submit()"
                @class(['input min-w-0 max-w-full truncate py-1.5 pr-8 font-medium', 'w-full' => $stacked, 'flex-1 lg:max-w-56 lg:flex-none' => ! $stacked])>
            @foreach ($companies as $company)
                <option value="{{ $company->id }}" @selected($company->id === $activeCompanyId)>{{ $company->name }}</option>
            @endforeach
        </select>
    @else
        <span @class(['inline-flex min-w-0 items-center gap-1.5 text-sm font-medium', 'text-white' => $stacked, 'text-slate-700' => ! $stacked])>
            <x-icon name="building" class="size-4 shrink-0 text-slate-400" /> <span class="truncate">{{ $companies->first()?->name ?? 'No company' }}</span>
        </span>
    @endif

    @if ($locations->count() > 0)
        <label class="sr-only" for="{{ $prefix }}-location">Branch</label>
        <select id="{{ $prefix }}-location" name="location_id" onchange="this.form.submit()"
                @class(['input min-w-0 max-w-full truncate py-1.5 pr-8', 'w-full' => $stacked, 'flex-1 lg:max-w-56 lg:flex-none' => ! $stacked])>
            @if ($locations->count() > 1)
                <option value="">All my branches</option>
            @endif
            @foreach ($locations as $location)
                <option value="{{ $location->id }}" @selected($location->id === $activeLocationId)>{{ $location->code }} · {{ $location->name }}</option>
            @endforeach
        </select>
    @endif
</form>
