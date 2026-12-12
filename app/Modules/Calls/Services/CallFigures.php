<?php

namespace App\Modules\Calls\Services;

use App\Models\User;
use App\Modules\Calls\Models\CallReview;
use App\Modules\Calls\Models\PhoneCall;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Every call figure — the dashboard's cards, each person's performance, the calls by hour, the quality of the calls reviewed and a review's score — is
 * worked out here and only here; the dashboard, the reports and the Today board read it. Always over the calls the viewer may see (CallAccess).
 *
 * Definitions (FORMULAS.md, "Calls"):
 *  - **talk time** = the seconds of connected calls; **average call** = talk time ÷ connected calls that lasted any time;
 *  - **missed** = incoming calls missed or rejected; **not answered** = outgoing calls that did not connect;
 *  - **time between calls** (the brochure's "idle time"), per person and day = from the start of the first call to the end of the last, less the talk
 *    time that day; summed over the days. It says how a calling day was spent, not whether the person was working: time on other work counts as "between";
 *  - **to call back** = CallAccess's rule PhoneCall::scopeToReturn, as of now;
 *  - a review's **score** = Σ(weight × done 1 / partly ½ / not done 0) ÷ Σ(weight of the checks that applied) × 100.
 */
final class CallFigures
{
    public const FACTORS = ['yes' => '1', 'partly' => '0.5', 'no' => '0'];

    public function __construct(private readonly CallAccess $access) {}

    /**
     * The calls $viewer may see that started in [from, to], optionally only these people's.
     *
     * @param  list<int>|null  $people
     * @return Builder<PhoneCall>
     */
    public function calls(User $viewer, CarbonInterface $from, CarbonInterface $to, ?array $people = null): Builder
    {
        return $this->access->restrict(PhoneCall::query(), $viewer)
            ->whereBetween('phone_calls.started_at', [$from, $to])
            ->when($people !== null, fn (Builder $q) => $q->whereIn('phone_calls.user_id', $people));
    }

    /**
     * @param  Builder<PhoneCall>  $calls
     * @return array{calls: int, outgoing: int, incoming: int, connected: int, missed: int, not_answered: int, talk_seconds: int, average_seconds: int|null, numbers: int, leads: int}
     */
    public function totals(Builder $calls): array
    {
        $row = (clone $calls)->toBase()->selectRaw(
            "count(*) as calls, sum(direction = 'outgoing') as outgoing, sum(direction = 'incoming') as incoming, sum(outcome = 'connected') as connected, "
            ."sum(direction = 'incoming' and outcome in ('missed', 'rejected')) as missed, sum(direction = 'outgoing' and outcome <> 'connected') as not_answered, "
            ."coalesce(sum(duration_seconds), 0) as talk, sum(outcome = 'connected' and duration_seconds > 0) as talked, count(distinct phone) as numbers, count(distinct lead_id) as leads"
        )->first();

        $talk = (int) ($row->talk ?? 0);
        $talked = (int) ($row->talked ?? 0);

        return [
            'calls' => (int) ($row->calls ?? 0), 'outgoing' => (int) ($row->outgoing ?? 0), 'incoming' => (int) ($row->incoming ?? 0),
            'connected' => (int) ($row->connected ?? 0), 'missed' => (int) ($row->missed ?? 0), 'not_answered' => (int) ($row->not_answered ?? 0),
            'talk_seconds' => $talk, 'average_seconds' => $talked === 0 ? null : intdiv($talk, $talked),
            'numbers' => (int) ($row->numbers ?? 0), 'leads' => (int) ($row->leads ?? 0),
        ];
    }

    /**
     * One row per person with calls in the period, the most talk time first.
     *
     * @param  Builder<PhoneCall>  $calls
     * @return list<array{user_id: int, name: string, calls: int, outgoing: int, incoming: int, connected: int, missed: int, not_answered: int, talk_seconds: int, average_seconds: int|null, between_seconds: int, days: int, first_call: string|null, last_call: string|null, to_call_back: int}>
     */
    public function byPerson(Builder $calls, User $viewer, int $windowDays, ?CarbonInterface $now = null): array
    {
        $now ??= now();

        $days = (clone $calls)->toBase()
            ->selectRaw('user_id, date(started_at) as day, min(started_at) as first_at, max(date_add(started_at, interval duration_seconds second)) as last_end, '
                ."count(*) as calls, sum(direction = 'outgoing') as outgoing, sum(direction = 'incoming') as incoming, sum(outcome = 'connected') as connected, "
                ."sum(direction = 'incoming' and outcome in ('missed', 'rejected')) as missed, sum(direction = 'outgoing' and outcome <> 'connected') as not_answered, "
                ."coalesce(sum(duration_seconds), 0) as talk, sum(outcome = 'connected' and duration_seconds > 0) as talked")
            ->groupBy('user_id', DB::raw('date(started_at)'))
            ->get();

        $people = [];

        foreach ($days as $d) {
            $id = (int) $d->user_id;
            $p = $people[$id] ?? ['user_id' => $id, 'calls' => 0, 'outgoing' => 0, 'incoming' => 0, 'connected' => 0, 'missed' => 0, 'not_answered' => 0, 'talk_seconds' => 0,
                'talked' => 0, 'between_seconds' => 0, 'days' => 0, 'first_call' => null, 'last_call' => null];

            foreach (['calls', 'outgoing', 'incoming', 'connected', 'missed', 'not_answered', 'talked'] as $k) {
                $p[$k] += (int) $d->{$k};
            }

            $p['talk_seconds'] += (int) $d->talk;
            $p['days']++;
            $span = CarbonImmutable::parse((string) $d->first_at)->diffInSeconds(CarbonImmutable::parse((string) $d->last_end), true);
            $p['between_seconds'] += max(0, (int) $span - (int) $d->talk);
            $p['first_call'] = $p['first_call'] === null || (string) $d->first_at < $p['first_call'] ? (string) $d->first_at : $p['first_call'];
            $p['last_call'] = $p['last_call'] === null || (string) $d->last_end > $p['last_call'] ? (string) $d->last_end : $p['last_call'];
            $people[$id] = $p;
        }

        $names = User::query()->whereKey(array_keys($people))->pluck('name', 'id');
        $toCallBack = $people === [] ? collect() : $this->access->restrict(PhoneCall::query(), $viewer)->toReturn($now, $windowDays)
            ->whereIn('phone_calls.user_id', array_keys($people))->toBase()->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');

        $rows = [];

        foreach ($people as $id => $p) {
            $rows[] = [
                'user_id' => $id, 'name' => (string) ($names[$id] ?? '—'),
                'calls' => $p['calls'], 'outgoing' => $p['outgoing'], 'incoming' => $p['incoming'], 'connected' => $p['connected'], 'missed' => $p['missed'],
                'not_answered' => $p['not_answered'], 'talk_seconds' => $p['talk_seconds'], 'average_seconds' => $p['talked'] === 0 ? null : intdiv($p['talk_seconds'], $p['talked']),
                'between_seconds' => $p['between_seconds'], 'days' => $p['days'], 'first_call' => $p['first_call'], 'last_call' => $p['last_call'],
                'to_call_back' => (int) ($toCallBack[$id] ?? 0),
            ];
        }

        usort($rows, fn (array $a, array $b) => [$b['talk_seconds'], $b['calls'], $a['name']] <=> [$a['talk_seconds'], $a['calls'], $b['name']]);

        return $rows;
    }

    /**
     * Calls in each hour of the day (00–23), made and received.
     *
     * @param  Builder<PhoneCall>  $calls
     * @return array{labels: list<string>, outgoing: list<int>, incoming: list<int>}
     */
    public function byHour(Builder $calls): array
    {
        $rows = (clone $calls)->toBase()->selectRaw("hour(started_at) as h, sum(direction = 'outgoing') as outgoing, sum(direction = 'incoming') as incoming")
            ->groupBy(DB::raw('hour(started_at)'))->get()->keyBy('h');

        $out = ['labels' => [], 'outgoing' => [], 'incoming' => []];

        for ($h = 0; $h < 24; $h++) {
            $out['labels'][] = sprintf('%02d:00', $h);
            $out['outgoing'][] = (int) ($rows[$h]->outgoing ?? 0);
            $out['incoming'][] = (int) ($rows[$h]->incoming ?? 0);
        }

        return $out;
    }

    /**
     * How the reviewed calls did: per person (reviews, average score) and per check (how often it was done, out of 100), over the reviews of the calls
     * in $calls.
     *
     * @param  Builder<PhoneCall>  $calls
     * @return array{reviews: int, average: string|null, people: list<array{user_id: int, name: string, reviews: int, average: string|null}>, checks: list<array{name: string, rated: int, done_percent: string|null}>}
     */
    public function quality(Builder $calls): array
    {
        $ids = (clone $calls)->select('phone_calls.id');

        $people = CallReview::query()->toBase()->join('phone_calls', 'phone_calls.id', '=', 'call_reviews.phone_call_id')
            ->whereIn('call_reviews.phone_call_id', $ids)
            ->selectRaw('phone_calls.user_id, count(*) as reviews, avg(call_reviews.score) as average')
            ->groupBy('phone_calls.user_id')->get();

        $names = User::query()->whereKey($people->pluck('user_id')->all())->pluck('name', 'id');

        $checks = DB::table('call_review_lines')->join('call_reviews', 'call_reviews.id', '=', 'call_review_lines.call_review_id')
            ->whereIn('call_reviews.phone_call_id', $ids)->where('call_review_lines.rating', '<>', 'na')
            ->selectRaw("call_review_lines.check_name, count(*) as rated, avg(case call_review_lines.rating when 'yes' then 100 when 'partly' then 50 else 0 end) as done")
            ->groupBy('call_review_lines.check_name')->orderBy('done')->orderBy('call_review_lines.check_name')->get();

        $total = (int) $people->sum('reviews');
        $weighted = $people->reduce(fn (float $carry, object $p) => $carry + ((float) $p->average) * (int) $p->reviews, 0.0);

        return [
            'reviews' => $total,
            'average' => $total === 0 ? null : number_format($weighted / $total, 1, '.', ''),
            'people' => $people->map(fn (object $p) => [
                'user_id' => (int) $p->user_id, 'name' => (string) ($names[(int) $p->user_id] ?? '—'), 'reviews' => (int) $p->reviews,
                'average' => $p->average === null ? null : number_format((float) $p->average, 1, '.', ''),
            ])->sortBy('average')->values()->all(),
            'checks' => $checks->map(fn (object $c) => [
                'name' => (string) $c->check_name, 'rated' => (int) $c->rated, 'done_percent' => $c->done === null ? null : number_format((float) $c->done, 1, '.', ''),
            ])->all(),
        ];
    }

    /**
     * A review's score out of 100 from its lines, or null when every check was "does not apply".
     *
     * @param  list<array{weight: int, rating: string}>  $lines
     */
    public static function score(array $lines): ?string
    {
        $earned = '0';
        $possible = '0';

        foreach ($lines as $line) {
            if (! array_key_exists($line['rating'], self::FACTORS)) {
                continue;   // does not apply
            }

            $weight = (string) max(1, (int) $line['weight']);
            $earned = bcadd($earned, bcmul($weight, self::FACTORS[$line['rating']], 4), 4);
            $possible = bcadd($possible, $weight, 4);
        }

        if (bccomp($possible, '0', 4) === 0) {
            return null;
        }

        // half away from zero, to two places
        return bcdiv(bcadd(bcdiv(bcmul($earned, '10000', 4), $possible, 4), '0.5', 4), '100', 2);
    }
}
