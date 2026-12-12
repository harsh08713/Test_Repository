<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallFigures;
use App\Modules\Calls\Services\CallSettings;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use stdClass;

/** Each person's calls over the period — CallFigures' own figures, so the call dashboard, this report and its export agree. */
final class CallPerformance extends Report
{
    public function key(): string
    {
        return 'call-performance';
    }

    public function title(): string
    {
        return 'Call performance';
    }

    public function description(): string
    {
        return 'Per person: calls made and received, how many got through, talk time, the average call, the time between calls, missed calls still to call back, and the average review score.';
    }

    public function group(): string
    {
        return 'Leads';
    }

    public function permission(): string
    {
        return 'phone_call.view';
    }

    public function filters(): array
    {
        return ['date', 'person', 'team'];
    }

    public function dateLabel(): string
    {
        return 'Calls between';
    }

    public function note(): string
    {
        return '“Between calls” runs from the start of each day’s first call to the end of its last, less the talk time — time on other work counts in it. “To call back” is as of now. With no dates, this month so far.';
    }

    public function columns(): array
    {
        return [
            new C('name', 'Person'), new C('calls', 'Calls', C::NUMBER), new C('outgoing', 'Made', C::NUMBER), new C('incoming', 'Received', C::NUMBER),
            new C('connected', 'Got through', C::NUMBER), new C('missed', 'Missed', C::NUMBER), new C('not_answered', 'Not answered', C::NUMBER),
            new C('talk', 'Talk time'), new C('talk_minutes', 'Talk (minutes)', C::NUMBER), new C('average', 'Average call'), new C('between', 'Between calls'),
            new C('days', 'Days with calls', C::NUMBER), new C('to_call_back', 'To call back', C::NUMBER), new C('review_score', 'Average review score'),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $figures = app(CallFigures::class);
        $from = CarbonImmutable::parse($input->from ?? now()->startOfMonth()->toDateString())->startOfDay();
        $to = CarbonImmutable::parse($input->to ?? now()->toDateString())->endOfDay();
        $calls = $figures->calls($user, $from, $to, $input->peopleIds);
        $scores = collect($figures->quality($calls)['people'])->keyBy('user_id');

        return collect($figures->byPerson($calls, $user, app(CallSettings::class)->windowDays()))->map(fn (array $r): stdClass => $this->asRow([
            'name' => $r['name'], 'calls' => $r['calls'], 'outgoing' => $r['outgoing'], 'incoming' => $r['incoming'], 'connected' => $r['connected'],
            'missed' => $r['missed'], 'not_answered' => $r['not_answered'], 'talk' => PhoneCall::talk($r['talk_seconds']),
            'talk_minutes' => number_format($r['talk_seconds'] / 60, 1, '.', ''), 'average' => $r['average_seconds'] === null ? '—' : PhoneCall::talk($r['average_seconds']),
            'between' => PhoneCall::talk($r['between_seconds']), 'days' => $r['days'], 'to_call_back' => $r['to_call_back'],
            'review_score' => $scores[$r['user_id']]['average'] ?? '—',
        ]))->values();
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->collection($input, $user);

        return [
            'People' => number_format($rows->count()),
            'Calls' => number_format((int) $rows->sum('calls')),
            'Got through' => number_format((int) $rows->sum('connected')),
        ];
    }
}
