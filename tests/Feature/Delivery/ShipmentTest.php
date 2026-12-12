<?php

use App\Modules\Analytics\Services\TodayBoard;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Delivery\Http\Livewire\MyDeliveries;
use App\Modules\Delivery\Http\Livewire\ShipmentForm;
use App\Modules\Delivery\Http\Livewire\ShipmentList;
use App\Modules\Delivery\Http\Livewire\ShipmentShow;
use App\Modules\Delivery\Models\Carrier;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Models\ShipmentEvent;
use App\Modules\Delivery\Services\ShipmentAccess;
use App\Modules\Delivery\Services\ShipmentFigures;
use App\Modules\Delivery\Services\ShipmentService;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Notifications\PortalLink;
use App\Modules\Portal\Services\PortalAccountService;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesOrderService;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Deliveries: an issued invoice's goods booked on a carrier, followed step by step to the customer's place, delivered (to whom, when, where the phone was), and
 * how long it took. Hand-calculated: dispatched 12-10-2026 10:00, delivered 14-10-2026 14:30 = 52.5 hours ("2 days 4 hours"), promised by 15-10 → on time.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24', 'gstin' => gstinFor('24', 'ABCDE1234F')]);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);

    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->bde2 = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->approver = makeUser(['Approver'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->store = makeUser(['Inventory User'], [$this->acme]);
    $this->driver = makeUser(['Delivery Staff'], [$this->acme], [$this->ahd]);
    $this->driver2 = makeUser(['Delivery Staff'], [$this->acme], [$this->ahd]);
    makeTeam($this->acme, $this->manager, [$this->bde, $this->bde2]);

    $this->customer = makeCustomer($this->acme, 'Shree Ganesh Industries', ['credit_limit' => '5000000', 'credit_days' => '30']);
    $this->bolt = makeUsableItem($this->acme);
    makeStandardRate($this->acme, $this->bolt, $this->ahd, '125.50');

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->courier = ($this->do)(fn () => Carrier::query()->create(['code' => 'CX', 'name' => 'Courier Express', 'kind' => 'courier', 'tracking_url' => 'https://track.example.test/awb/{number}']));
    $this->van = ($this->do)(fn () => Carrier::query()->create(['code' => 'VAN', 'name' => 'Our van', 'kind' => 'own_fleet']));

    // an issued invoice of the BDE's customer, through the real order chain
    $this->invoice = function () {
        $deal = makeDeal($this->acme, $this->bde, makeLead($this->acme, $this->bde, $this->ahd, [], [lineRow($this->bolt, '10', '')]), ['customer_ledger_id' => (string) $this->customer->id]);
        $order = makeSalesOrder($this->acme, $this->bde, approveDocument($this->acme, $deal, $this->bde, $this->approver), $this->customer, [], null, 'approved', $this->approver);

        return SalesInvoice::withoutGlobalScopes(Tenancy::SCOPES)->where('sales_order_id', $order->id)->sole();
    };
    $this->input = fn (array $over = []) => [
        'carrier_id' => (string) $this->courier->id, 'tracking_number' => 'CX1234567890', 'promised_by' => '2026-10-15', 'packages' => '2', 'weight_kg' => '12.5',
        'contact_name' => 'Ramesh Patel', 'contact_phone' => '98250 12345', 'address_line1' => 'Plot 12, GIDC Estate', 'city' => 'Vatva', 'pin_code' => '382445', 'state_name' => 'Gujarat', ...$over,
    ];
    $this->book = fn (SalesInvoice $invoice, array $over = [], $by = null) => ($this->do)(fn () => app(ShipmentService::class)->create($invoice, ($this->input)($over), $by ?? $this->accounts));
    $this->step = fn (Shipment $s, string $status, string $at, array $over = [], $by = null, string $source = 'screen') => ($this->do)(fn () => app(ShipmentService::class)
        ->track($s->fresh(), ['status' => $status, 'occurred_at' => $at, ...$over], $by ?? $this->accounts, $source));
    $this->seen = fn ($user) => ($this->do)(fn () => app(ShipmentAccess::class)->restrict(Shipment::query(), $user)->pluck('shipments.id')->all());
});

afterEach(fn () => Carbon::setTestNow());

it('books a numbered shipment of an issued invoice, and refuses what is not sensible', function () {
    $invoice = ($this->invoice)();
    $s = ($this->book)($invoice);

    expect($s->shipment_number)->toBe('SH/AHD/26-27/00001')->and($s->status)->toBe('booked')->and($s->customer_name)->toBe('Shree Ganesh Industries')
        ->and($s->contact_phone)->toBe('9825012345')->and((string) $s->declared_value)->toBe((string) $invoice->grand_total)->and($s->packages)->toBe(2)
        ->and($s->events()->pluck('status')->all())->toBe(['booked'])
        ->and(($this->do)(fn () => app(ShipmentService::class)->defaultsFor($invoice))['declared_value'])->toBe((string) $invoice->grand_total);

    $try = fn (array $over) => fn () => ($this->book)($invoice, $over);
    expect($try(['carrier_id' => '']))->toThrow(ValidationException::class)
        ->and($try(['tracking_number' => 'CX1234567890']))->toThrow(ValidationException::class, 'already on shipment SH/AHD/26-27/00001')   // the same AWB twice
        ->and($try(['tracking_number' => '', 'pin_code' => '12345']))->toThrow(ValidationException::class)
        ->and($try(['tracking_number' => '', 'promised_by' => '2026-10-01']))->toThrow(ValidationException::class)   // before the invoice
        ->and($try(['tracking_number' => '', 'driver_user_id' => (string) $this->driver->id]))->toThrow(ValidationException::class, 'own vehicle')   // a courier has no driver of ours
        ->and($try(['carrier_id' => (string) $this->van->id, 'tracking_number' => '', 'driver_user_id' => (string) $this->bde->id]))->toThrow(ValidationException::class)   // does not deliver
        ->and(Shipment::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(1);

    ($this->do)(fn () => app(SalesOrderService::class)->cancel($invoice->order()->withoutGlobalScopes(Tenancy::SCOPES)->sole(), 'Customer withdrew the order', $this->manager));
    expect(fn () => ($this->book)($invoice->fresh(), ['tracking_number' => 'CX999']))->toThrow(FieldRuleException::class, 'cancelled');
});

it('follows the journey a step at a time, never back and never earlier, and works out how long it took', function () {
    $s = ($this->book)(($this->invoice)(), ['tracking_number' => '']);
    Carbon::setTestNow('2026-10-14 15:00:00');

    expect(fn () => ($this->step)($s, 'dispatched', '2026-10-12 10:00'))->toThrow(ValidationException::class, 'tracking number');   // a courier needs its AWB first

    ($this->do)(fn () => app(ShipmentService::class)->update($s->fresh(), ($this->input)(['tracking_number' => 'CX55501']), $this->accounts));
    ($this->step)($s, 'dispatched', '2026-10-12 10:00', ['location' => 'Ahmedabad hub']);
    ($this->step)($s, 'in_transit', '2026-10-13 08:00', ['location' => 'Vadodara hub']);
    ($this->step)($s, 'out_for_delivery', '2026-10-14 09:00');

    expect(fn () => ($this->step)($s, 'in_transit', '2026-10-14 10:00'))->toThrow(ValidationException::class, 'does not go back a step')
        ->and(fn () => ($this->step)($s, 'delivered', '2026-10-14 08:00'))->toThrow(ValidationException::class, 'earlier than the last step')
        ->and(fn () => ($this->step)($s, 'delivered', '2026-10-14 16:00'))->toThrow(ValidationException::class, 'future')
        ->and(fn () => ($this->step)($s, 'failed_attempt', '2026-10-14 11:00'))->toThrow(ValidationException::class, 'Say what happened');

    ($this->step)($s, 'failed_attempt', '2026-10-14 11:00', ['remarks' => 'Gate closed for lunch']);
    ($this->step)($s, 'out_for_delivery', '2026-10-14 13:00');   // tried again: the same step as a failed attempt
    $done = ($this->step)($s, 'delivered', '2026-10-14 14:30', ['received_by' => 'Ramesh Patel']);

    $figures = app(ShipmentFigures::class);
    expect($done->status)->toBe('delivered')->and($done->dispatched_at->format('Y-m-d H:i'))->toBe('2026-10-12 10:00')->and($done->delivered_at->format('Y-m-d H:i'))->toBe('2026-10-14 14:30')
        ->and($done->received_by)->toBe('Ramesh Patel')->and($figures->hours($done))->toBe('52.5')->and($figures->took($done))->toBe('2 days 4 hours')->and($figures->onTime($done))->toBeTrue()
        ->and($done->events()->pluck('status')->all())->toBe(['booked', 'dispatched', 'in_transit', 'out_for_delivery', 'failed_attempt', 'out_for_delivery', 'delivered'])
        ->and(fn () => ($this->step)($s, 'returned', '2026-10-14 14:45', ['remarks' => 'Refused']))->toThrow(FieldRuleException::class, 'nothing more')
        ->and(fn () => ($this->do)(fn () => $done->fresh()->forceFill(['city' => 'Surat'])->save()))->toThrow(LogicException::class)
        ->and(fn () => ($this->do)(fn () => ShipmentEvent::query()->where('shipment_id', $s->id)->firstOrFail()->forceFill(['location' => 'X'])->save()))->toThrow(LogicException::class)
        ->and(fn () => ($this->do)(fn () => $done->fresh()->delete()))->toThrow(LogicException::class);
});

it('lets our own delivery person record the delivery, who received it and where the phone was — only for their own deliveries', function () {
    $s = ($this->book)(($this->invoice)(), ['carrier_id' => (string) $this->van->id, 'tracking_number' => '', 'vehicle_number' => 'gj-01 ab 1234', 'driver_user_id' => (string) $this->driver->id]);
    expect($s->vehicle_number)->toBe('GJ01AB1234')->and($s->driver_name)->toBe($this->driver->name)->and(($this->seen)($this->driver))->toBe([$s->id])->and(($this->seen)($this->driver2))->toBe([]);

    Carbon::setTestNow('2026-10-13 11:00:00');
    ($this->step)($s, 'out_for_delivery', '', [], $this->driver, 'app');

    expect(fn () => ($this->step)($s, 'delivered', '', [], $this->driver, 'app'))->toThrow(ValidationException::class, 'who received')
        ->and(fn () => ($this->step)($s, 'returned', '', ['remarks' => 'Refused'], $this->driver, 'app'))->toThrow(ValidationException::class)   // the office's to say
        ->and(fn () => ($this->step)($s, 'delivered', '', ['received_by' => 'X'], $this->driver2, 'app'))->toThrow(FieldRuleException::class);   // not theirs

    Livewire::actingAs($this->driver2)->test(MyDeliveries::class)->assertDontSee($s->shipment_number);
    Livewire::actingAs($this->driver)->test(MyDeliveries::class)->assertSee($s->shipment_number)
        ->call('startStep', $s->id, 'delivered')->assertSet('receivedBy', 'Ramesh Patel')
        ->set('latitude', '23.0225')->set('longitude', '72.5714')->set('accuracy', '12.4')->call('saveStep')->assertHasNoErrors();

    $done = $s->fresh();
    $event = ShipmentEvent::query()->where('shipment_id', $s->id)->where('status', 'delivered')->sole();
    expect($done->status)->toBe('delivered')->and($done->received_by)->toBe('Ramesh Patel')->and((string) $done->delivery_latitude)->toBe('23.0225000')->and($done->delivery_accuracy_m)->toBe(12)
        ->and($event->source)->toBe('app')->and($event->recorded_by)->toBe($this->driver->id)->and($event->mapLink())->toBe('https://www.google.com/maps?q=23.0225,72.5714');
    Livewire::actingAs($this->driver)->test(MyDeliveries::class)->assertSee('Finished in the last two days');
});

it('shows a shipment to those who may see its invoice, to dispatch, and to its delivery person only', function () {
    $s = ($this->book)(($this->invoice)());

    expect(($this->seen)($this->bde))->toBe([$s->id])->and(($this->seen)($this->bde2))->toBe([])->and(($this->seen)($this->manager))->toBe([$s->id])
        ->and(($this->seen)($this->store))->toBe([$s->id])->and(($this->seen)($this->driver))->toBe([]);

    Livewire::actingAs($this->bde2)->test(ShipmentShow::class, ['shipment' => ($this->do)(fn () => Shipment::query()->findOrFail($s->id))])->assertForbidden();
    Livewire::actingAs($this->bde)->test(ShipmentShow::class, ['shipment' => ($this->do)(fn () => Shipment::query()->findOrFail($s->id))])->assertSee($s->shipment_number)->assertDontSee('Record what happened next');
    Livewire::actingAs($this->store)->test(ShipmentList::class)->assertSeeHtml('wire:key="sh-'.$s->id.'"');
    Livewire::actingAs($this->driver)->test(ShipmentList::class)->assertForbidden();
});

it('counts late deliveries the same way on the Today board and the list', function () {
    $s = ($this->book)(($this->invoice)());
    Carbon::setTestNow('2026-10-13 09:00:00');
    ($this->step)($s, 'dispatched', '2026-10-12 18:00');
    Carbon::setTestNow('2026-10-17 09:00:00');

    $tiles = ($this->do)(function () {
        $this->actingAs($this->accounts);

        return collect(app(TodayBoard::class)->tiles($this->accounts))->keyBy('key');
    });

    expect($s->fresh()->isLate())->toBeTrue()->and(app(ShipmentFigures::class)->daysLate($s->fresh(), now()))->toBe(2)
        ->and($tiles['deliveries_late']['count'])->toBe(1)->and($tiles['deliveries_late']['url'])->toBe(route('delivery.shipments.index', ['status' => 'late']));
    Livewire::actingAs($this->accounts)->withQueryParams(['status' => 'late'])->test(ShipmentList::class)->assertSeeHtml('wire:key="sh-'.$s->id.'"');
});

it('cancels only before the goods leave, and a cancelled shipment frees its tracking number', function () {
    $invoice = ($this->invoice)();
    $s = ($this->book)($invoice);
    ($this->do)(fn () => app(ShipmentService::class)->cancel($s->fresh(), 'Booked on the wrong courier', $this->accounts));

    $again = ($this->book)($invoice);   // the same AWB is free again
    ($this->step)($again, 'dispatched', '2026-10-12 09:30');

    expect($s->fresh()->status)->toBe('cancelled')->and($again->fresh()->status)->toBe('dispatched')
        ->and(fn () => ($this->do)(fn () => app(ShipmentService::class)->cancel($again->fresh(), 'Too late', $this->accounts)))->toThrow(FieldRuleException::class, 'has not left');
});

it('books from the invoice, records a step, opens the carrier’s tracking page and prints the labels on the screens', function () {
    $invoice = ($this->invoice)();

    Livewire::actingAs($this->accounts)->withQueryParams(['invoice' => (string) $invoice->id])->test(ShipmentForm::class)
        ->assertSet('invoiceId', $invoice->id)->assertSet('form.declared_value', (string) $invoice->grand_total)
        ->set('form.carrier_id', (string) $this->courier->id)->set('form.tracking_number', 'CX777')->set('form.address_line1', 'Plot 12, GIDC Estate')
        ->set('form.city', 'Vatva')->set('form.pin_code', '382445')->set('form.promised_by', '2026-10-16')->call('save')->assertHasNoErrors();
    Livewire::withQueryParams([]);

    $s = Shipment::withoutGlobalScopes(Tenancy::SCOPES)->sole();
    $page = fn () => Livewire::actingAs($this->accounts)->test(ShipmentShow::class, ['shipment' => ($this->do)(fn () => Shipment::query()->findOrFail($s->id))]);

    $page()->assertSee('Track on Courier Express')->assertSeeHtml('https://track.example.test/awb/CX777')
        ->set('step.status', 'dispatched')->set('step.location', 'Ahmedabad hub')->call('recordStep')->assertHasNoErrors();
    expect($s->fresh()->status)->toBe('dispatched');

    $pdf = $this->actingAs($this->accounts)->get(route('delivery.shipments.label', $s));
    $pdf->assertOk();
    expect($pdf->headers->get('content-type'))->toBe('application/pdf');
    $this->actingAs($this->bde2)->get(route('delivery.shipments.label', $s))->assertForbidden();
});

it('reports every shipment with its delivery time, and each carrier’s record', function () {
    $s = ($this->book)(($this->invoice)());
    $second = ($this->invoice)();
    Carbon::setTestNow('2026-10-14 15:00:00');
    ($this->step)($s, 'dispatched', '2026-10-12 10:00');
    ($this->step)($s, 'delivered', '2026-10-14 14:30', ['received_by' => 'Ramesh Patel']);
    $late = ($this->book)($second, ['tracking_number' => 'CX42', 'promised_by' => '2026-10-13']);
    ($this->step)($late, 'dispatched', '2026-10-14 15:00');

    $run = function (string $key, array $raw = []) {
        $report = app(ReportCatalog::class)->find($key);

        return ($this->do)(function () use ($report, $raw) {
            $this->actingAs($this->accounts);

            return [collect(iterator_to_array($report->rows(ReportInput::resolve($report, $raw, $this->accounts), $this->accounts), false)), $report];
        });
    };

    [$rows, $register] = $run('shipments');
    expect($register->canRun($this->accounts))->toBeTrue()->and($register->canRun($this->driver))->toBeFalse()
        ->and($rows->map(fn ($r) => [$r['shipment_number'], $r['hours'], $r['on_time_label'], $r['status_label']])->all())->toBe([
            [$late->shipment_number, null, '', 'Dispatched'],
            [$s->shipment_number, '52.5', 'Yes', 'Delivered'],
        ]);

    [$carriers] = $run('carrier-performance');
    expect($carriers->sole())->toMatchArray(['carrier' => 'Courier Express', 'shipments' => 2, 'delivered' => 1, 'on_time' => 1, 'on_time_percent' => '100.0', 'average_hours' => '52.5', 'on_the_way' => 1]);
});

it('lets the delivery person’s phone list their deliveries and record one, once', function () {
    $s = ($this->book)(($this->invoice)(), ['carrier_id' => (string) $this->van->id, 'tracking_number' => '', 'driver_user_id' => (string) $this->driver->id]);
    $other = ($this->book)(($this->invoice)(), ['tracking_number' => 'CX9001']);
    Carbon::setTestNow('2026-10-13 11:00:00');

    $list = apiCall('GET', '/api/v1/shipments', [], $this->driver);
    $list->assertOk();
    expect(collect($list->json('data'))->pluck('number')->all())->toBe([$s->shipment_number]);

    $key = idem();
    $body = ['status' => 'delivered', 'received_by' => 'Ramesh Patel', 'latitude' => 23.0225, 'longitude' => 72.5714, 'accuracy_m' => 8, 'location' => 'Customer’s gate'];
    apiCall('POST', "/api/v1/shipments/{$s->id}/events", $body, $this->driver, $key)->assertCreated()->assertJsonPath('data.status', 'delivered');
    apiCall('POST', "/api/v1/shipments/{$s->id}/events", $body, $this->driver, $key)->assertCreated();   // the same request again is replayed

    expect(ShipmentEvent::query()->where('shipment_id', $s->id)->where('status', 'delivered')->count())->toBe(1)->and((string) $s->fresh()->delivery_longitude)->toBe('72.5714000');

    apiCall('POST', "/api/v1/shipments/{$other->id}/events", $body, $this->driver, idem())->assertNotFound();   // not theirs: not found
    apiCall('POST', "/api/v1/shipments/{$s->id}/events", $body, $this->driver, idem())->assertStatus(409)->assertJsonPath('error.code', 'state_conflict');
});

it('shows the customer their shipments and the journey in the portal — never our notes, the driver or the phone’s position', function () {
    app(SettingsService::class)->set('portal.enabled', true, $this->acme->id);
    $invoice = ($this->invoice)();
    $s = ($this->book)($invoice, ['remarks' => 'Fragile — handle the cartons upright']);
    Carbon::setTestNow('2026-10-13 09:00:00');
    ($this->step)($s, 'dispatched', '2026-10-12 18:00', ['location' => 'Ahmedabad hub', 'remarks' => 'Loaded late: driver complained']);

    $this->actingAs($this->manager);
    app(TenantContext::class)->flush();
    $account = ($this->do)(fn () => app(PortalAccountService::class)->invite([
        'customer_ledger_id' => (string) $this->customer->id, 'location_id' => (string) $this->ahd->id, 'name' => 'Ravi Shah', 'email' => 'ravi@ganesh.example', 'mobile' => '9825012345',
    ], $this->manager)['account']);
    $url = null;
    Notification::assertSentTo($account, PortalLink::class, function (PortalLink $n) use (&$url) {
        $url = $n->url;

        return true;
    });
    ($this->do)(fn () => app(PortalAccountService::class)->setPassword(basename(parse_url((string) $url, PHP_URL_PATH)), 'invite', ['password' => 'Portal-Pass-2026', 'password_confirmation' => 'Portal-Pass-2026']));

    Auth::forgetGuards();
    Auth::guard('portal')->setUser(PortalUser::query()->findOrFail($account->id));
    app(TenantContext::class)->flush();

    $this->get(route('portal.invoices.show', $invoice->id))->assertOk()
        ->assertSee($s->shipment_number)->assertSee('CX1234567890')->assertSee('Track on Courier Express')->assertSee('Ahmedabad hub')
        ->assertDontSee('Fragile')->assertDontSee('driver complained');
});
