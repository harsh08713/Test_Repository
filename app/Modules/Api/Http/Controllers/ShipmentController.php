<?php

namespace App\Modules\Api\Http\Controllers;

use App\Modules\Api\Http\Requests\PagedRequest;
use App\Modules\Api\Http\Requests\ShipmentEventRequest;
use App\Modules\Api\Support\ApiResponse;
use App\Modules\Api\Support\ApiTime;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Models\ShipmentEvent;
use App\Modules\Delivery\Services\ShipmentAccess;
use App\Modules\Delivery\Services\ShipmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Deliveries over the API, for our own delivery people's phones. `GET /shipments` lists what the caller may see — with `mine=1` (or for someone who only delivers)
 * the deliveries assigned to them that are still on the way, nearest promise first; `POST /shipments/{id}/events` records a step through ShipmentService (the same
 * door as the screens), with the phone's position when it has one. A shipment outside the caller's reach is a 404; a step the shipment's state refuses is a 409.
 */
class ShipmentController extends ApiController
{
    public function __construct(private readonly ShipmentAccess $access) {}

    public function index(PagedRequest $request): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($user->can('shipment.deliver') || Gate::forUser($user)->allows('viewAny', Shipment::class), 403);

        $mine = $request->boolean('mine') || ! Gate::forUser($user)->allows('viewAny', Shipment::class);
        $query = $this->access->restrict(Shipment::query(), $user)->with('carrier')
            ->when($mine, fn ($q) => $q->where('shipments.driver_user_id', $user->getKey())->whereIn('shipments.status', Shipment::ON_THE_WAY)->orderBy('shipments.promised_by'))
            ->orderByDesc('shipments.id');
        $page = $query->paginate($request->perPage());

        return ApiResponse::page($page, $page->getCollection()->map(fn (Shipment $s) => $this->present($s, false))->all());
    }

    public function show(Request $request, string $shipment): JsonResponse
    {
        $model = $this->access->restrict(Shipment::query(), $this->user($request))->with(['carrier', 'events'])->whereKey((int) $shipment)->firstOrFail();

        return ApiResponse::data($this->present($model, true));
    }

    public function event(ShipmentEventRequest $request, string $shipment, ShipmentService $service): JsonResponse
    {
        $user = $this->user($request);
        $model = $this->access->restrict(Shipment::query(), $user)->whereKey((int) $shipment)->firstOrFail();

        if ($model->isFinished()) {
            return ApiResponse::error('state_conflict', "This shipment is {$model->statusLabel()}: nothing more is recorded on it.", 409);
        }

        Gate::forUser($user)->authorize('track', $model);

        $saved = $service->track($model, [
            'status' => $request->input('status'), 'occurred_at' => ApiTime::parse($request->input('occurred_at'))?->format('Y-m-d H:i:s') ?? '',
            'location' => $request->input('location'), 'remarks' => $request->input('remarks'), 'received_by' => $request->input('received_by'),
            'latitude' => $request->input('latitude'), 'longitude' => $request->input('longitude'), 'accuracy_m' => $request->input('accuracy_m'),
        ], $user, 'app');

        return ApiResponse::data($this->present($saved->load(['carrier', 'events']), true), 201);
    }

    /** @return array<string, mixed> */
    private function present(Shipment $s, bool $detail): array
    {
        $out = [
            'id' => $s->id, 'number' => $s->shipment_number, 'status' => $s->status, 'status_label' => $s->statusLabel(), 'status_at' => ApiTime::iso($s->status_at),
            'customer_name' => $s->customer_name, 'contact_name' => $s->contact_name, 'contact_phone' => $s->contact_phone,
            'address' => $s->addressLines(), 'pin_code' => $s->pin_code, 'packages' => $s->packages, 'promised_by' => $s->promised_by->toDateString(),
            'carrier' => $s->carrier?->name, 'tracking_number' => $s->tracking_number, 'tracking_url' => $s->carrier?->trackingLink($s->tracking_number),
            'delivered_at' => ApiTime::iso($s->delivered_at), 'received_by' => $s->received_by, 'is_late' => $s->isLate(),
        ];

        if ($detail) {
            $out['events'] = $s->events->map(fn (ShipmentEvent $e) => [
                'status' => $e->status, 'occurred_at' => ApiTime::iso($e->occurred_at), 'location' => $e->location, 'remarks' => $e->remarks,
                'received_by' => $e->received_by, 'source' => $e->source, 'has_position' => $e->latitude !== null,
            ])->all();
        }

        return $out;
    }
}
