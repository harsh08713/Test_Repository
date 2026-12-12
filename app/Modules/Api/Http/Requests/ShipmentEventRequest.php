<?php

namespace App\Modules\Api\Http\Requests;

/**
 * One step of a delivery, sent by our delivery person's phone. Only the shape is checked here; whether the step may be recorded (theirs to deliver, never back a
 * step, never earlier than the last one, who received it) is ShipmentService's decision.
 */
class ShipmentEventRequest extends ApiRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', 'max:20'],
            'occurred_at' => ['nullable', 'string', 'max:40'],
            'location' => ['nullable', 'string', 'max:150'],
            'remarks' => ['nullable', 'string', 'max:300'],
            'received_by' => ['nullable', 'string', 'max:150'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
