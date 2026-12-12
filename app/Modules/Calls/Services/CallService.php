<?php

namespace App\Modules\Calls\Services;

use App\Models\User;
use App\Modules\Calls\Models\CallCheck;
use App\Modules\Calls\Models\CallReview;
use App\Modules\Calls\Models\CallReviewLine;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Support\PhoneNumber;
use App\Modules\CRM\Enums\LeadStage;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\CRM\Models\Lead;
use App\Modules\CRM\Services\LeadAccess;
use App\Modules\CRM\Services\LeadService;
use App\Modules\Shared\Support\AcceptedFiles;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The one door for calls: recording one (typed in on a screen or sent by a phone app), adding its recording, and reviewing it.
 *
 * A call is always the actor's own: nobody records a call on someone else's phone. The number is kept in one form (PhoneNumber); the lead is the one
 * named (which the person must be able to see) or, failing that, the newest open lead with that mobile number among the leads the person may see.
 * A call that **connected** with a lead is a contact: the lead's `last_contacted_at` moves forward to it (never back), and a lead still *New* becomes
 * *Contacted* — as a follow-up whose outcome counts as contact does — so the SLA sweep, the lead score and the advice all see it.
 *
 * A phone app sends its own id for each call (`device_call_id`): a call sent again is the same call (the unique key is the backstop), so a sync that is
 * repeated never doubles the call log.
 */
final class CallService
{
    /** How far back a phone app may send calls from. */
    public const OLDEST_DAYS = 90;

    /** The longest a single call may be said to have lasted (12 hours). */
    public const MAX_SECONDS = 43200;

    /** Largest recording kept, in kilobytes (20 MB). */
    public const RECORDING_MAX_KB = 20480;

    public function __construct(
        private readonly LeadAccess $leads,
        private readonly LeadService $leadService,
        private readonly CallAccess $access,
    ) {}

    /**
     * Record one call on the actor's phone.
     *
     * @param  array<string, mixed>  $input  direction, outcome, channel, phone, started_at, duration_seconds (or duration "m:ss"), lead_id, notes, device_call_id
     * @return array{call: PhoneCall, created: bool} created = false when a phone app sent a call it had already sent
     *
     * @throws ValidationException keyed "{$prefix}.field"
     */
    public function log(array $input, User $actor, string $source = 'manual', string $prefix = 'call'): array
    {
        Gate::forUser($actor)->authorize('create', PhoneCall::class);

        $data = $this->validate($input, $actor, $prefix);
        $data['source'] = $source === 'device' ? 'device' : 'manual';

        if ($data['device_call_id'] !== null && ($existing = $this->sent($actor, $data['device_call_id'])) !== null) {
            return ['call' => $existing, 'created' => false];
        }

        try {
            $call = DB::transaction(function () use ($data, $actor) {
                $call = new PhoneCall;
                $call->forceFill([...$data, 'user_id' => $actor->getKey(), 'created_by' => $actor->getKey()])->save();

                if ($call->isConnected() && $call->lead_id !== null) {
                    $this->contacted($call, $actor);
                }

                return $call;
            });
        } catch (UniqueConstraintViolationException $e) {
            // the same call sent twice at once: the other request kept it
            $existing = $data['device_call_id'] === null ? null : $this->sent($actor, $data['device_call_id']);

            if ($existing === null) {
                throw $e;
            }

            return ['call' => $existing, 'created' => false];
        }

        return ['call' => $call->refresh(), 'created' => true];
    }

    /**
     * Keep a recording of a call: an audio file, checked by what it really is, on the private disk under a random name. A call has one recording; it is
     * never replaced or removed here.
     *
     * @throws FieldRuleException
     */
    public function addRecording(PhoneCall $call, UploadedFile $file, User $actor): PhoneCall
    {
        if (! $this->access->mayAddRecording($actor, $call)) {
            throw new FieldRuleException($call->hasRecording() ? 'This call already has a recording.' : 'You cannot add a recording to this call.');
        }

        ['extension' => $extension, 'mime' => $mime] = AcceptedFiles::checkAudio($file, self::RECORDING_MAX_KB);

        $path = $file->storeAs('call-recordings/'.$call->company_id, Str::random(40).'.'.$extension, 'local');

        if ($path === false) {
            throw new FieldRuleException('The recording could not be kept. Try again.');
        }

        // claim the call's one recording: whoever stamps it first keeps theirs
        $claimed = PhoneCall::query()->whereKey($call->getKey())->whereNull('recording_path')->update([
            'recording_path' => $path, 'recording_name' => AcceptedFiles::cleanName($file->getClientOriginalName(), $extension), 'recording_mime' => $mime,
            'recording_size' => (int) $file->getSize(), 'recording_added_at' => now(), 'recording_added_by' => $actor->getKey(), 'updated_at' => now(),
        ]);

        if ($claimed !== 1) {
            Storage::disk('local')->delete($path);

            throw new FieldRuleException('This call already has a recording.');
        }

        return $call->refresh();
    }

    /**
     * Review a connected call against the company's checklist. Every active check must be rated (done, partly, not done, does not apply); the score is
     * worked out from the ratings (CallFigures::score), never typed. Made once: the call's row lock and the unique key keep it to one.
     *
     * @param  array<int|string, string>  $ratings  check id => yes|partly|no|na
     *
     * @throws FieldRuleException|ValidationException
     */
    public function review(PhoneCall $call, array $ratings, ?string $comments, User $actor): CallReview
    {
        $comments = trim((string) $comments) === '' ? null : trim((string) $comments);

        if ($comments !== null && mb_strlen($comments) > 2000) {
            throw ValidationException::withMessages(['comments' => 'The comments may not be longer than 2000 characters.']);
        }

        $checks = CallCheck::query()->where('status', 'active')->orderBy('sort_order')->orderBy('id')->get();

        if ($checks->isEmpty()) {
            throw new FieldRuleException('The company has no call checklist yet: add the checks first (Calls → Call checklist).');
        }

        $lines = [];
        $missing = [];

        foreach ($checks as $i => $check) {
            $rating = (string) ($ratings[$check->id] ?? $ratings[(string) $check->id] ?? '');

            if (! array_key_exists($rating, CallReview::RATINGS)) {
                $missing["ratings.{$check->id}"] = "Say how the call did on “{$check->name}”.";

                continue;
            }

            $lines[] = ['call_check_id' => $check->id, 'check_name' => $check->name, 'weight' => max(1, (int) $check->weight), 'rating' => $rating, 'line_no' => $i + 1];
        }

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }

        try {
            return DB::transaction(function () use ($call, $lines, $comments, $actor) {
                $locked = PhoneCall::query()->lockForUpdate()->findOrFail($call->getKey());
                $problem = $this->access->reviewProblem($actor, $locked);

                if ($problem !== null) {
                    throw new FieldRuleException($problem);
                }

                $review = new CallReview;
                $review->forceFill([
                    'company_id' => $locked->company_id, 'phone_call_id' => $locked->getKey(), 'reviewer_id' => $actor->getKey(),
                    'score' => CallFigures::score($lines), 'comments' => $comments, 'created_at' => now(),
                ])->save();

                foreach ($lines as $line) {
                    (new CallReviewLine)->forceFill([...$line, 'company_id' => $locked->company_id, 'call_review_id' => $review->getKey()])->save();
                }

                return $review;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldRuleException('This call has already been reviewed.');
        }
    }

    /** The lead a call with this number is about, among the leads the person may see: open leads first, then the newest. */
    public function leadFor(string $phone, User $actor): ?Lead
    {
        if (preg_match('/^\d{10}$/', $phone) !== 1) {
            return null;   // leads keep a mobile number; a landline or a number abroad is not matched
        }

        return $this->leads->restrict(Lead::query(), $actor)->where('leads.mobile', $phone)
            ->orderByRaw("CASE WHEN leads.stage IN ('won', 'lost') THEN 1 ELSE 0 END")->orderByDesc('leads.id')->first();
    }

    /** A call this person's phone already sent. */
    private function sent(User $actor, string $deviceCallId): ?PhoneCall
    {
        return PhoneCall::query()->where('user_id', $actor->getKey())->where('device_call_id', $deviceCallId)->first();
    }

    /** A connected call with a lead is a contact: move last_contacted_at forward (never back) and a new lead to Contacted. */
    private function contacted(PhoneCall $call, User $actor): void
    {
        Lead::query()->whereKey($call->lead_id)
            ->where(fn ($q) => $q->whereNull('last_contacted_at')->orWhere('last_contacted_at', '<', $call->started_at))
            ->update(['last_contacted_at' => $call->started_at]);

        $lead = Lead::query()->find($call->lead_id);

        if ($lead !== null && $lead->stage === LeadStage::New) {
            $this->leadService->changeStage($lead, LeadStage::Contacted, $actor, 'After a call that got through ('.PhoneCall::talk($call->duration_seconds).')');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validate(array $input, User $actor, string $prefix): array
    {
        $key = fn (string $field): string => $prefix === '' ? $field : "{$prefix}.{$field}";
        $text = fn (string $field): string => is_scalar($input[$field] ?? null) ? trim((string) $input[$field]) : '';
        $errors = [];

        $direction = $text('direction');
        $outcome = $text('outcome');
        $channel = $text('channel') === '' ? 'sim' : $text('channel');

        if (! array_key_exists($direction, PhoneCall::DIRECTIONS)) {
            $errors[$key('direction')] = 'Say whether the call was made or received.';
        } elseif (! in_array($outcome, PhoneCall::OUTCOMES_FOR[$direction], true)) {
            $errors[$key('outcome')] = 'An '.strtolower(PhoneCall::DIRECTIONS[$direction]).' call is '.implode(', ', array_map(fn ($o) => strtolower(PhoneCall::OUTCOMES[$o]), PhoneCall::OUTCOMES_FOR[$direction])).'.';
        }

        if (! array_key_exists($channel, PhoneCall::CHANNELS)) {
            $errors[$key('channel')] = 'Choose how the call was made.';
        }

        $phone = PhoneNumber::normalise($text('phone'));

        if ($phone === null) {
            $errors[$key('phone')] = 'Enter the number: a 10-digit mobile, or a landline or international number (5 to 15 digits).';
        }

        $startedAt = $this->moment($input['started_at'] ?? null);
        $now = CarbonImmutable::now();

        if ($startedAt === null) {
            $errors[$key('started_at')] = 'Enter when the call was, as a date and time.';
        } elseif ($startedAt->gt($now->addMinutes(5))) {
            $errors[$key('started_at')] = 'A call cannot be in the future.';
        } elseif ($startedAt->lt($now->subDays(self::OLDEST_DAYS))) {
            $errors[$key('started_at')] = 'Calls older than '.self::OLDEST_DAYS.' days are not kept.';
        }

        $seconds = $this->seconds($input['duration_seconds'] ?? ($input['duration'] ?? null));

        if ($seconds === null || $seconds < 0 || $seconds > self::MAX_SECONDS) {
            $errors[$key('duration')] = 'Enter how long you talked, as minutes:seconds (for example 3:20) — at most 12 hours.';
        }

        $device = $text('device_call_id');

        if ($device !== '' && preg_match('/^[A-Za-z0-9._:\-]{1,80}$/', $device) !== 1) {
            $errors[$key('device_call_id')] = 'The phone’s id for the call may hold only letters, digits and . _ : - (at most 80).';
        }

        $notes = $text('notes');

        if (mb_strlen($notes) > 1000) {
            $errors[$key('notes')] = 'The notes may not be longer than 1000 characters.';
        }

        $lead = null;
        $leadId = $text('lead_id');

        if ($leadId !== '') {
            $lead = ctype_digit($leadId) ? $this->leads->restrict(Lead::query(), $actor)->whereKey((int) $leadId)->first() : null;

            if ($lead === null) {
                $errors[$key('lead_id')] = 'That is not a lead you can see.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        /** @var string $phone */
        /** @var CarbonImmutable $startedAt */
        $lead ??= $this->leadFor($phone, $actor);

        return [
            'direction' => $direction, 'outcome' => $outcome, 'channel' => $channel, 'phone' => $phone, 'started_at' => $startedAt,
            'duration_seconds' => $outcome === 'connected' ? (int) $seconds : 0,   // nobody talked on a call that did not get through
            'lead_id' => $lead?->getKey(), 'device_call_id' => $device === '' ? null : $device, 'notes' => $notes === '' ? null : $notes,
        ];
    }

    private function moment(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value));
        } catch (Throwable) {
            return null;
        }
    }

    /** Seconds from a number of seconds, or from "m:ss" / "h:mm:ss" as a person types it. */
    private function seconds(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        $value = is_scalar($value) ? trim((string) $value) : '';

        if ($value === '') {
            return 0;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        if (preg_match('/^(?:(\d{1,2}):)?(\d{1,3}):([0-5]\d)$/', $value, $m) === 1) {
            return ((int) $m[1]) * 3600 + ((int) $m[2]) * 60 + (int) $m[3];
        }

        return null;
    }
}
