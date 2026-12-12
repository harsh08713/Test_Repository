<?php

namespace App\Modules\Api\Http\Controllers;

use App\Modules\Api\Http\Requests\CallBatchRequest;
use App\Modules\Api\Support\ApiResponse;
use App\Modules\Api\Support\ApiTime;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\Calls\Services\CallService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * A phone app sends its call log here — the calls on the signed-in person's own phone. Each call is recorded through CallService, the same door as the
 * screens, and answered on its own: `created`, `duplicate` (the phone sent it before: same `device_call_id`) or `rejected` with the reasons. One bad call
 * never stops the rest. A time without an offset is company wall-clock time.
 */
class CallController extends ApiController
{
    public function __construct(private readonly CallService $calls) {}

    public function store(CallBatchRequest $request): JsonResponse
    {
        Gate::authorize('create', PhoneCall::class);
        $user = $this->user($request);
        $results = [];

        foreach (array_values((array) $request->input('calls', [])) as $i => $call) {
            $call = (array) $call;
            // to the second: the order of a missed call and the call back matters
            $call['started_at'] = ApiTime::parse($call['started_at'] ?? null)?->format('Y-m-d H:i:s');

            try {
                ['call' => $saved, 'created' => $created] = $this->calls->log($call, $user, 'device', '');
                $results[] = [
                    'index' => $i, 'device_call_id' => $saved->device_call_id, 'status' => $created ? 'created' : 'duplicate', 'id' => $saved->getKey(),
                    'lead_id' => $saved->lead_id, 'phone' => $saved->phone,
                ];
            } catch (ValidationException $e) {
                $results[] = ['index' => $i, 'device_call_id' => is_scalar($call['device_call_id'] ?? null) ? (string) $call['device_call_id'] : null,
                    'status' => 'rejected', 'errors' => $e->errors()];
            }
        }

        $counts = array_count_values(array_column($results, 'status'));

        return ApiResponse::data($results, 200, [
            'created' => $counts['created'] ?? 0, 'duplicate' => $counts['duplicate'] ?? 0, 'rejected' => $counts['rejected'] ?? 0,
        ]);
    }
}
