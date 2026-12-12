{{-- "Today": late and waiting work across the modules, and the person's latest notifications. Each tile opens the list behind its number. Embedded: no <x-status /> here. --}}
@php
    $tones = [
        'danger' => ['box' => 'border-rose-200 bg-rose-50 hover:border-rose-400', 'num' => 'text-rose-700', 'icon' => 'exclamation-triangle'],
        'warn' => ['box' => 'border-amber-200 bg-amber-50 hover:border-amber-400', 'num' => 'text-amber-700', 'icon' => 'clock'],
        'info' => ['box' => 'border-sky-200 bg-sky-50 hover:border-sky-400', 'num' => 'text-sky-700', 'icon' => 'bell'],
    ];
    $calm = ['box' => 'border-slate-200 bg-white hover:border-slate-400', 'num' => 'text-slate-400', 'icon' => 'check'];
@endphp
<section class="card" aria-labelledby="today-heading" data-testid="today-board">
    <div class="card-header flex items-center justify-between gap-3">
        <h2 id="today-heading" class="text-xs font-semibold uppercase tracking-wide text-slate-500">Today</h2>
        <button type="button" wire:click="$refresh" class="inline-flex min-h-7 items-center gap-1 text-xs font-medium text-slate-500 hover:text-slate-800">
            <span wire:loading.remove wire:target="$refresh">Refresh</span><span wire:loading wire:target="$refresh">Refreshing…</span>
        </button>
    </div>
    <div class="card-body grid gap-5 lg:grid-cols-3">
        <ul class="grid content-start gap-3 sm:grid-cols-2 lg:col-span-2 xl:grid-cols-3" aria-label="Work that is late or waiting">
            @foreach ($tiles as $tile)
                @php $look = $tile['count'] > 0 ? $tones[$tile['tone']] : $calm; @endphp
                <li wire:key="tile-{{ $tile['key'] }}">
                    <a href="{{ $tile['url'] }}" wire:navigate data-tile="{{ $tile['key'] }}" class="flex h-full flex-col rounded-lg border p-3 transition {{ $look['box'] }}">
                        <x-icon :name="$look['icon']" class="size-4 {{ $look['num'] }}" />
                        <span class="mt-2 text-2xl font-semibold tabular-nums {{ $look['num'] }}" data-count>{{ number_format($tile['count']) }}</span>
                        <span class="text-xs text-slate-600">{{ $tile['label'] }}</span>
                        @if ($tile['hint'])<span class="mt-0.5 text-xs text-slate-500">{{ $tile['hint'] }}</span>@endif
                    </a>
                </li>
            @endforeach
        </ul>

        <div class="rounded-lg border border-slate-200" aria-labelledby="today-notes">
            <div class="flex items-center justify-between border-b border-slate-100 px-3 py-2">
                <h3 id="today-notes" class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-slate-500">
                    My notifications
                    @if ($this->unread > 0)<span class="badge bg-brand-50 text-brand-700">{{ $this->unread }}</span>@endif
                </h3>
                @if ($this->unread > 0)
                    <button type="button" wire:click="markAllRead" class="min-h-7 text-xs font-medium text-brand-600 hover:text-brand-700">Mark all read</button>
                @endif
            </div>
            <ul class="divide-y divide-slate-100">
                @forelse ($this->notices as $notice)
                    <li wire:key="note-{{ $notice->id }}">
                        <button type="button" wire:click="readNotification('{{ $notice->id }}')" class="block w-full px-3 py-2.5 text-left hover:bg-slate-50 {{ $notice->read_at ? '' : 'bg-brand-50/50' }}">
                            <span class="block text-sm text-slate-800">{{ $notice->data['message'] ?? $notice->data['title'] ?? 'Notification' }}</span>
                            <span class="mt-0.5 block text-xs text-slate-500">{{ $notice->created_at->diffForHumans() }}</span>
                        </button>
                    </li>
                @empty
                    <li class="px-3 py-6 text-center text-sm text-slate-500">You are all caught up.</li>
                @endforelse
            </ul>
        </div>
    </div>
</section>
