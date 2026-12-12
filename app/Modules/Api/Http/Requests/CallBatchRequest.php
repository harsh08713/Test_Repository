<?php

namespace App\Modules\Api\Http\Requests;

use App\Modules\Api\Support\Scalar;

/**
 * A phone's call log, up to 100 calls at a time. Only the shape is checked here; whether each call is allowed (a number, a time, an outcome that fits its
 * direction, a lead the person may see) is CallService's decision, call by call.
 */
class CallBatchRequest extends ApiRequest
{
    public const MAX_CALLS = 100;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'calls' => ['required', 'array', 'min:1', 'max:'.self::MAX_CALLS],
            'calls.*' => ['required', 'array'],
            'calls.*.direction' => ['required', 'string', 'max:10'],
            'calls.*.outcome' => ['required', 'string', 'max:15'],
            'calls.*.channel' => ['nullable', 'string', 'max:10'],
            'calls.*.phone' => ['required', 'string', 'max:30'],
            'calls.*.started_at' => ['required', 'string', 'max:40'],
            'calls.*.duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'calls.*.device_call_id' => ['nullable', 'string', 'max:80'],
            'calls.*.lead_id' => ['nullable', new Scalar],
            'calls.*.notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
