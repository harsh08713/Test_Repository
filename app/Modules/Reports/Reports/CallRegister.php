<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallAccess;
use App\Modules\Calls\Services\CallFigures;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every call in the period that the person may see (their own, the people they manage, or everyone — CallAccess, the call list's own reach). Whether a call
 * was with a lead is said, never which one: seeing a call does not open its lead. Read only.
 */
final class CallRegister extends Report
{
    public function key(): string
    {
        return 'call-register';
    }

    public function title(): string
    {
        return 'Calls';
    }

    public function description(): string
    {
        return 'Every call made and received in the period: who, when, the number, what happened, the talk time, whether it was with a lead, and its review score.';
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
        return ['date', 'person', 'team', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Call on';
    }

    public function choiceLabel(): string
    {
        return 'What happened';
    }

    public function choices(): array
    {
        return PhoneCall::OUTCOMES;
    }

    public function note(): string
    {
        return 'Talk time counts connected calls only. “Missed” calls are received calls nobody answered; an outgoing call that did not get through is “not answered” or “busy”.';
    }

    public function columns(): array
    {
        return [
            new C('started_at', 'When', C::DATETIME), new C('person_name', 'Who'), new C('direction_label', 'Call'), new C('outcome_label', 'What happened'),
            new C('channel_label', 'On'), new C('phone', 'Number'), new C('talk_seconds', 'Talk (seconds)', C::NUMBER), new C('with_lead', 'With a lead'),
            new C('recorded', 'Recording'), new C('review_score', 'Review score'), new C('source_label', 'Recorded from'),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        return $this->base($input, $user)
            ->leftJoin('users', 'users.id', '=', 'phone_calls.user_id')
            ->leftJoin('call_reviews', 'call_reviews.phone_call_id', '=', 'phone_calls.id')
            ->select(['phone_calls.id', 'phone_calls.started_at', 'phone_calls.direction', 'phone_calls.outcome', 'phone_calls.channel', 'phone_calls.phone',
                'phone_calls.duration_seconds as talk_seconds', 'phone_calls.source', 'phone_calls.lead_id', 'phone_calls.recording_path', 'users.name as person_name',
                'call_reviews.score as review_score'])
            ->orderByDesc('phone_calls.started_at')->orderByDesc('phone_calls.id');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);
        $out['direction_label'] = PhoneCall::DIRECTIONS[(string) data_get($row, 'direction')] ?? '';
        $out['outcome_label'] = PhoneCall::OUTCOMES[(string) data_get($row, 'outcome')] ?? '';
        $out['channel_label'] = PhoneCall::CHANNELS[(string) data_get($row, 'channel')] ?? '';
        $out['source_label'] = PhoneCall::SOURCES[(string) data_get($row, 'source')] ?? '';
        $out['with_lead'] = data_get($row, 'lead_id') === null ? 'No' : 'Yes';
        $out['recorded'] = data_get($row, 'recording_path') === null ? 'No' : 'Yes';

        return $out;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $t = app(CallFigures::class)->totals($this->base($input, $user));

        return [
            'Calls' => number_format($t['calls']),
            'Got through' => number_format($t['connected']),
            'Missed' => number_format($t['missed']),
            'Talk time' => PhoneCall::talk($t['talk_seconds']),
        ];
    }

    /** @return Builder<PhoneCall> the calls asked for, in the person's reach, with no columns chosen */
    private function base(ReportInput $input, User $user): Builder
    {
        $query = app(CallAccess::class)->restrict(PhoneCall::query(), $user);

        $this->between($query, 'phone_calls.started_at', $input, true);
        $input->peopleIds === null || $query->whereIn('phone_calls.user_id', $input->peopleIds);
        $input->choice === null || $query->where('phone_calls.outcome', $input->choice);

        return $query;
    }
}
