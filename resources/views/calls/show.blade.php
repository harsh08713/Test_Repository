@php
    use App\Modules\Calls\Models\PhoneCall;
    use App\Modules\Calls\Support\PhoneNumber;
    use App\Modules\Shared\Support\Format;

    $c = $phoneCall;
    $review = $c->review;
@endphp
<div class="space-y-5">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="text-sm text-slate-500"><a href="{{ route('calls.index') }}" wire:navigate class="hover:underline">Calls</a> /</p>
            <h1 class="text-2xl font-semibold text-slate-900">{{ $c->label() }} — {{ PhoneNumber::display($c->phone) }}</h1>
            <p class="mt-1 text-sm text-slate-500">{{ $c->user?->name }} · {{ Format::dateTime($c->started_at) }} · {{ PhoneCall::CHANNELS[$c->channel] ?? $c->channel }} · {{ PhoneCall::SOURCES[$c->source] ?? $c->source }}</p>
        </div>
        <a href="tel:{{ PhoneNumber::dial($c->phone) }}" class="btn-secondary">Call this number</a>
    </div>

    @if ($notice !== '')<p class="rounded-md bg-emerald-50 px-4 py-2 text-sm text-emerald-800" aria-live="polite" data-testid="call-notice">{{ $notice }}</p>@endif

    <section class="card" aria-labelledby="cs-facts">
        <div class="card-header"><h2 id="cs-facts" class="text-sm font-semibold text-slate-900">The call</h2></div>
        <dl class="card-body grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-slate-500">Talk time</dt><dd class="font-medium tabular-nums">{{ PhoneCall::talk($c->duration_seconds) }}</dd></div>
            <div><dt class="text-slate-500">Lead</dt><dd>@if ($opensLead)<a href="{{ route('crm.leads.show', $c->lead) }}" wire:navigate class="text-brand-700 hover:underline">{{ $c->lead->name }} ({{ $c->lead->lead_number }})</a>@elseif ($c->lead !== null) A lead you do not work on @else None matched @endif</dd></div>
            @if ($c->isMissed())
                <div><dt class="text-slate-500">Called back</dt><dd>{{ $c->returned_at === null ? 'Not yet (as last checked)' : 'Got through at '.Format::dateTime($c->returned_at) }}</dd></div>
            @endif
            @if ($c->notes)<div class="sm:col-span-2"><dt class="text-slate-500">Notes</dt><dd class="whitespace-pre-line">{{ $c->notes }}</dd></div>@endif
        </dl>
    </section>

    <section class="card" aria-labelledby="cs-rec" data-testid="recording">
        <div class="card-header"><h2 id="cs-rec" class="text-sm font-semibold text-slate-900">Recording</h2></div>
        <div class="card-body space-y-3 text-sm">
            @if ($c->hasRecording())
                @if ($mayListen)
                    @if ($playable)
                        <audio controls preload="none" class="w-full max-w-xl" src="{{ route('calls.recording', $c) }}" data-testid="recording-player"></audio>
                    @endif
                    <p class="text-slate-500">{{ $c->recording_name }} · added {{ Format::dateTime($c->recording_added_at) }} · <a href="{{ route('calls.recording', ['call' => $c, 'download' => 1]) }}" class="text-brand-700 hover:underline">Download</a>@if (! $playable) <span>(this kind of recording may not play in a browser)</span>@endif</p>
                @else
                    <p class="text-slate-500">A recording is kept. Listening to other people’s calls needs the right to listen to call recordings.</p>
                @endif
            @elseif ($mayAddRecording)
                <form wire:submit="keepRecording" class="flex flex-wrap items-end gap-3">
                    <div>
                        <label for="cs-file" class="label">Add the recording <span class="font-normal text-slate-500">(MP3, M4A, WAV, OGG, AMR, 3GP — at most 20 MB)</span></label>
                        <input id="cs-file" type="file" wire:model="recording" accept="{{ $acceptAudio }}" class="input">
                        @error('recording')<p class="error">{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="btn-secondary" wire:loading.attr="disabled" wire:target="recording,keepRecording">Keep it</button>
                </form>
                <p class="text-xs text-slate-500">Recording a call is the company’s responsibility: tell the other person when calls are recorded.</p>
            @else
                <p class="text-slate-500">No recording.</p>
            @endif
        </div>
    </section>

    <section class="card" aria-labelledby="cs-review" data-testid="review">
        <div class="card-header"><h2 id="cs-review" class="text-sm font-semibold text-slate-900">Quality review</h2></div>
        <div class="card-body space-y-3 text-sm">
            @if ($review !== null)
                <p><span class="text-2xl font-semibold tabular-nums" data-testid="review-score">{{ $review->score === null ? '—' : rtrim(rtrim((string) $review->score, '0'), '.') }}</span> <span class="text-slate-500">out of 100 · by {{ $review->reviewer?->name }} on {{ Format::dateTime($review->created_at) }}</span></p>
                <table class="data-table">
                    <thead><tr><th>Check</th><th class="text-right">Weight</th><th>How it went</th></tr></thead>
                    <tbody>
                        @foreach ($review->lines as $line)
                            <tr wire:key="rl-{{ $line->id }}"><td>{{ $line->check_name }}</td><td class="text-right tabular-nums">{{ $line->weight }}</td><td>{{ $ratingsList[$line->rating] ?? $line->rating }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($review->comments)<p class="whitespace-pre-line text-slate-700">{{ $review->comments }}</p>@endif
            @elseif ($reviewProblem === null)
                @if ($checks->isEmpty())
                    <p class="text-slate-500">The company has no call checklist yet.</p>
                @else
                    <form wire:submit="saveReview" class="space-y-3" data-testid="review-form">
                        <table class="data-table">
                            <thead><tr><th>Check</th><th class="text-right">Weight</th><th>How it went</th></tr></thead>
                            <tbody>
                                @foreach ($checks as $check)
                                    <tr wire:key="rc-{{ $check->id }}">
                                        <td>{{ $check->name }}</td>
                                        <td class="text-right tabular-nums">{{ $check->weight }}</td>
                                        <td>
                                            <label for="rate-{{ $check->id }}" class="sr-only">How the call did on {{ $check->name }}</label>
                                            <select id="rate-{{ $check->id }}" wire:model="ratings.{{ $check->id }}" class="input w-44">
                                                <option value="">Choose…</option>
                                                @foreach ($ratingsList as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                                            </select>
                                            @error('ratings.'.$check->id)<p class="error">{{ $message }}</p>@enderror
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <div>
                            <label for="cs-comments" class="label">What to keep doing, what to change <span class="font-normal text-slate-500">(optional)</span></label>
                            <textarea id="cs-comments" wire:model="comments" rows="3" class="input" maxlength="2000"></textarea>
                            @error('comments')<p class="error">{{ $message }}</p>@enderror
                        </div>
                        @error('review')<p class="error">{{ $message }}</p>@enderror
                        <button type="submit" class="btn-primary">Save the review</button>
                        <p class="text-xs text-slate-500">The score is worked out from the checks and their weights: done counts in full, partly half, not done nothing; a check that does not apply is left out. A review is final once saved.</p>
                    </form>
                @endif
            @else
                <p class="text-slate-500">Not reviewed. {{ $reviewProblem }}</p>
            @endif
        </div>
    </section>
</div>
