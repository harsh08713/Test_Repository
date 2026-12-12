<?php

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Sales\Http\Livewire\Invoices\SalesInvoiceGst;
use App\Modules\Sales\Http\Livewire\Invoices\SalesInvoiceShow;
use App\Modules\Sales\Models\GstDocument;
use App\Modules\Sales\Services\Gst\EInvoicePayload;
use App\Modules\Sales\Services\Gst\EWayBillPayload;
use App\Modules\Sales\Services\Gst\GstFilingService;
use App\Modules\Sales\Services\Gst\GstUnitCodes;
use App\Modules\Sales\Services\SalesPdf;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * GST e-invoice and e-way bill files. The invoice: 10 bolts at ₹125.50 (18 %) and 2.5 kg of wire at ₹80 (12 %) to a registered buyer in Gujarat, from a company in Gujarat — so CGST + SGST.
 * The invoice series is set to three digits so the number (SI/AHD/26-27/001) fits the portals' 16 characters; the default five digits make 18, which a test shows is refused.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 12:30:00');   // after the 10:05 acknowledgement and the 11:00 e-way bill the tests record (a time in the future is refused)
    Notification::fake();

    $this->acme = makeCompany('ACME', ['state_code' => '24', 'gstin' => gstinFor('24', 'ABCDE1234F'), 'legal_name' => 'Acme Industries Pvt Ltd', 'address_line1' => 'Plot 5, GIDC Estate',
        'city' => 'Ahmedabad', 'pin_code' => '382445', 'phone' => '07926580000', 'email' => 'accounts@acme.example']);
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD', ['state_code' => '24']);

    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->approver = makeUser(['Approver'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    makeTeam($this->acme, $this->manager, [$this->bde]);

    $this->customer = makeCustomer($this->acme, 'Shree Ganesh Industries', ['customer_kind' => 'b2b', 'gstin' => gstinFor('24', 'PQRSX5678K'), 'credit_limit' => '5000000', 'credit_days' => '30']);
    $this->bolt = makeUsableItem($this->acme, 'MS Hex Bolt M10');
    $this->wire = makeUsableItem($this->acme, 'Steel Wire 2mm', ['base_unit_id' => (string) unitId($this->acme, 'KG'), 'gst_rate' => '12']);
    makeStandardRate($this->acme, $this->bolt, $this->ahd, '125.50');
    makeStandardRate($this->acme, $this->wire, $this->ahd, '80');

    // invoice numbers of three digits: SI/AHD/26-27/001 is 16 characters
    DB::table('number_series')->insert(['company_id' => $this->acme->id, 'location_id' => $this->ahd->id, 'document_type' => 'sales_invoice', 'financial_year' => '26-27', 'prefix' => 'SI', 'padding' => 3,
        'last_number' => 0, 'created_at' => now(), 'updated_at' => now()]);

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };
    $deal = approveDocument($this->acme, makeDeal($this->acme, $this->bde, makeLead($this->acme, $this->bde, $this->ahd, [], [lineRow($this->bolt, '10', ''), lineRow($this->wire, '2.5', '')]), ['customer_ledger_id' => (string) $this->customer->id]), $this->bde, $this->approver);
    $this->invoice = makeSalesOrder($this->acme, $this->bde, $deal, $this->customer, [], null, 'approved', $this->approver)->invoice;

    $this->einvoice = fn ($invoice = null) => ($this->do)(fn () => app(EInvoicePayload::class)->build(($invoice ?? $this->invoice)->fresh()));
    $this->ewaybill = fn (array $transport, $invoice = null) => ($this->do)(fn () => app(EWayBillPayload::class)->build(($invoice ?? $this->invoice)->fresh(), $transport));
    $this->service = fn (callable $call, $by = null) => ($this->do)(function () use ($call, $by) {
        ($this->as)($by ?? $this->accounts);

        return $call(app(GstFilingService::class), $by ?? $this->accounts);
    });
    $this->road = ['distance' => '35', 'mode' => '1', 'vehicle_no' => 'gj 01 ab 1234'];
    $this->irn = str_repeat('a1b2c3d4', 8);
});

afterEach(fn () => Carbon::setTestNow());

// ---- the e-invoice file ------------------------------------------------------------------------------------------------------------------

it('builds the e-invoice from the invoice’s own copies, in the portal’s schema', function () {
    $built = ($this->einvoice)();
    $p = $built['payload'];
    $invoice = $this->invoice->fresh();

    expect($built['problems'])->toBe([])->and($invoice->invoice_number)->toBe('SI/AHD/26-27/001')
        ->and($p['Version'])->toBe('1.1')
        ->and($p['TranDtls'])->toBe(['TaxSch' => 'GST', 'SupTyp' => 'B2B', 'RegRev' => 'N', 'IgstOnIntra' => 'N'])
        ->and($p['DocDtls'])->toBe(['Typ' => 'INV', 'No' => 'SI/AHD/26-27/001', 'Dt' => '12/10/2026'])
        ->and($p['SellerDtls'])->toMatchArray(['Gstin' => gstinFor('24', 'ABCDE1234F'), 'LglNm' => 'Acme Industries Pvt Ltd', 'Addr1' => 'Plot 5, GIDC Estate', 'Loc' => 'Ahmedabad', 'Pin' => 382445, 'Stcd' => '24', 'Em' => 'accounts@acme.example'])
        // the order fixture bills to 12 Industrial Estate (380001) and ships to the customer's own address: "bill to – ship to"
        ->and($p['BuyerDtls'])->toMatchArray(['Gstin' => gstinFor('24', 'PQRSX5678K'), 'LglNm' => 'Shree Ganesh Industries', 'Addr1' => '12 Industrial Estate', 'Loc' => 'Ahmedabad', 'Pin' => 380001, 'Stcd' => '24', 'Pos' => '24'])
        ->and($p['ShipDtls'])->toMatchArray(['Addr1' => '12 Ashram Road', 'Loc' => 'Ahmedabad', 'Pin' => 380009, 'Stcd' => '24'])
        ->and($p['ItemList'])->toHaveCount(2)
        ->and($p['ItemList'][0])->toMatchArray(['SlNo' => '1', 'PrdDesc' => 'MS Hex Bolt M10', 'IsServc' => 'N', 'HsnCd' => '7318', 'Qty' => 10, 'Unit' => 'NOS', 'UnitPrice' => 125.5, 'AssAmt' => 1255, 'GstRt' => 18, 'CgstAmt' => 112.95, 'SgstAmt' => 112.95, 'IgstAmt' => 0])
        ->and($p['ItemList'][1])->toMatchArray(['Qty' => 2.5, 'Unit' => 'KGS', 'AssAmt' => 200, 'GstRt' => 12, 'CgstAmt' => 12, 'SgstAmt' => 12])
        ->and($p['ValDtls'])->toMatchArray(['AssVal' => 1455, 'CgstVal' => 124.95, 'SgstVal' => 124.95, 'IgstVal' => 0, 'RndOffAmt' => (float) $invoice->round_off, 'TotInvVal' => (float) $invoice->grand_total]);
});

it('refuses an invoice number the portal would refuse, and says how to fix it', function () {
    DB::table('sales_invoices')->where('id', $this->invoice->id)->update(['invoice_number' => 'SI/AHD/26-27/00001']);   // the default five digits

    $built = ($this->einvoice)();

    expect($built['payload'])->toBeNull()
        ->and($built['problems'][0])->toContain('18 characters')->toContain('at most 16')->toContain('Settings → Number series');
});

it('makes an e-invoice only for a registered buyer, and names every other gap', function () {
    DB::table('sales_invoices')->where('id', $this->invoice->id)->update(['customer_gstin' => null]);
    DB::table('sales_invoice_items')->where('sales_invoice_id', $this->invoice->id)->where('line_no', 2)->update(['hsn_code' => '']);
    DB::table('companies')->where('id', $this->acme->id)->update(['pin_code' => null]);

    $problems = ($this->einvoice)()['problems'];

    expect(collect($problems)->contains(fn ($p) => str_contains($p, 'registered buyer (B2B)')))->toBeTrue()
        ->and(collect($problems)->contains(fn ($p) => str_contains($p, 'Line 2 (Steel Wire 2mm) has no HSN')))->toBeTrue()
        ->and(collect($problems)->contains(fn ($p) => str_contains($p, 'company’s (or the branch’s) address has no valid PIN code')))->toBeTrue();

    DB::table('sales_invoices')->where('id', $this->invoice->id)->update(['status' => 'cancelled']);
    expect(($this->einvoice)()['problems'])->toContain('The invoice is cancelled.');
});

it('sends a unit with no GST code as OTH and says so', function () {
    expect(GstUnitCodes::for('kg'))->toBe('KGS')->and(GstUnitCodes::for('NOS'))->toBe('NOS')->and(GstUnitCodes::for('BOX'))->toBe('BOX')->and(GstUnitCodes::for('WEIRD'))->toBe('OTH');

    DB::table('units')->where('id', $this->wire->base_unit_id)->update(['code' => 'SPOOL']);
    $built = ($this->einvoice)();

    expect($built['payload']['ItemList'][1]['Unit'])->toBe('OTH')->and($built['notes'][0])->toContain('“SPOOL” has no GST unit code');
});

// ---- the e-way bill file -----------------------------------------------------------------------------------------------------------------------

it('builds the e-way bill with the transport details', function () {
    $built = ($this->ewaybill)($this->road);
    $bill = $built['payload']['billLists'][0];

    expect($built['problems'])->toBe([])->and($built['payload']['version'])->toBe('1.0.0621')
        ->and($bill)->toMatchArray(['userGstin' => gstinFor('24', 'ABCDE1234F'), 'supplyType' => 'O', 'subSupplyType' => 1, 'docType' => 'INV', 'docNo' => 'SI/AHD/26-27/001', 'docDate' => '12/10/2026',
            'fromPincode' => 382445, 'fromStateCode' => 24, 'toGstin' => gstinFor('24', 'PQRSX5678K'), 'toPincode' => 380009, 'toStateCode' => 24, 'actToStateCode' => 24, 'transactionType' => 2,   // goes to the shipping address: bill to – ship to
            'totalValue' => 1455, 'cgstValue' => 124.95, 'sgstValue' => 124.95, 'igstValue' => 0, 'transMode' => 1, 'transDistance' => '35', 'vehicleNo' => 'GJ01AB1234', 'vehicleType' => 'R'])
        ->and($bill['itemList'][0])->toMatchArray(['itemNo' => 1, 'hsnCode' => 7318, 'quantity' => 10, 'qtyUnit' => 'NOS', 'taxableAmount' => 1255, 'cgstRate' => 9, 'sgstRate' => 9, 'igstRate' => 0])
        ->and($built['notes'][0])->toContain('below ₹50,000');                                       // ₹1,705: usually not needed, still allowed
});

it('asks for what the transport needs, and sends an unregistered buyer as URP', function () {
    $problems = fn (array $t) => ($this->ewaybill)($t)['problems'];

    expect($problems(['distance' => '35', 'mode' => '1']))->toContain('By road, give the vehicle number, or the transporter’s ID (who will add the vehicle later).')
        ->and($problems(['distance' => '35', 'mode' => '1', 'vehicle_no' => 'HELLO']))->toContain('The vehicle number does not look like one (for example GJ01AB1234).')
        ->and($problems(['distance' => '5000', 'mode' => '1', 'vehicle_no' => 'GJ01AB1234'])[0])->toContain('distance in kilometres')
        ->and($problems(['distance' => '900', 'mode' => '2']))->toContain('By rail, air or ship, give the transport document number and date (railway receipt, airway bill, bill of lading).')
        ->and($problems(['distance' => '0', 'mode' => '1', 'transporter_id' => gstinFor('24', 'TRANS1234T')]))->toBe([]);   // Part A only: the transporter adds the vehicle

    DB::table('sales_invoices')->where('id', $this->invoice->id)->update(['customer_gstin' => null]);
    expect(($this->ewaybill)($this->road)['payload']['billLists'][0]['toGstin'])->toBe('URP');
});

// ---- preparing, registering, cancelling ------------------------------------------------------------------------------------------------------------------

it('keeps the file exactly as made, and hands the same bytes over for upload', function () {
    $doc = ($this->service)(fn ($s, $by) => $s->prepare($this->invoice, 'einvoice', [], $by));

    expect($doc->state)->toBe('prepared')->and($doc->payload_hash)->toBe(hash('sha256', $doc->payload))
        ->and(json_decode($doc->payload, true))->toBeArray()->toHaveCount(1)                       // the bulk upload takes a list of invoices
        ->and(json_decode($doc->payload, true)[0]['DocDtls']['No'])->toBe('SI/AHD/26-27/001');

    $download = $this->actingAs($this->accounts)->get(route('sales.gst-documents.download', $doc->id));
    $download->assertOk();

    expect($download->getContent())->toBe($doc->payload)->and($download->headers->get('content-disposition'))->toContain('einvoice-si-ahd-26-27-001.json');

    // made again while only prepared: the same row, a new file
    $again = ($this->service)(fn ($s, $by) => $s->prepare($this->invoice, 'einvoice', [], $by));
    expect($again->id)->toBe($doc->id)->and(GstDocument::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(1);
});

it('refuses to make a file the portal would refuse, listing why', function () {
    DB::table('sales_invoices')->where('id', $this->invoice->id)->update(['customer_gstin' => null]);

    try {
        ($this->service)(fn ($s, $by) => $s->prepare($this->invoice, 'einvoice', [], $by));
        $this->fail('a B2C invoice was prepared');
    } catch (ValidationException $e) {
        expect($e->errors()['problems'][0])->toContain('registered buyer');
    }

    expect(GstDocument::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(0);
});

it('records the IRN once, keeps a registered file as it was, and allows a new one only after a cancellation', function () {
    $doc = ($this->service)(fn ($s, $by) => $s->prepare($this->invoice, 'einvoice', [], $by));
    $register = fn (array $input) => ($this->service)(fn ($s, $by) => $s->register($doc->fresh(), $input, $by));

    expect(fn () => $register(['irn' => 'not-an-irn', 'ack_no' => '112010036000123', 'ack_date' => '2026-10-12 10:00']))->toThrow(ValidationException::class)
        ->and(fn () => $register(['irn' => $this->irn, 'ack_no' => '12', 'ack_date' => '2026-10-12 10:00']))->toThrow(ValidationException::class)
        ->and(fn () => $register(['irn' => $this->irn, 'ack_no' => '112010036000123', 'ack_date' => '2026-10-20']))->toThrow(ValidationException::class);   // in the future

    $registered = $register(['irn' => strtoupper($this->irn), 'ack_no' => '112010036000123', 'ack_date' => '2026-10-12T10:05']);

    expect($registered->state)->toBe('registered')->and($registered->irn)->toBe($this->irn)->and($registered->ack_date->format('Y-m-d H:i'))->toBe('2026-10-12 10:05')
        ->and(fn () => ($this->service)(fn ($s, $by) => $s->prepare($this->invoice, 'einvoice', [], $by)))->toThrow(FieldRuleException::class)
        ->and(fn () => $registered->forceFill(['payload' => '[]'])->save())->toThrow(LogicException::class)
        ->and(fn () => $registered->delete())->toThrow(LogicException::class);

    $cancelled = ($this->service)(fn ($s, $by) => $s->cancel($registered, 'Wrong quantity on line 2', $by));
    $fresh = ($this->service)(fn ($s, $by) => $s->prepare($this->invoice, 'einvoice', [], $by));

    expect($cancelled->state)->toBe('cancelled')->and($fresh->id)->not->toBe($registered->id)->and($fresh->state)->toBe('prepared')
        ->and(fn () => $cancelled->forceFill(['cancel_reason' => 'x'])->save())->toThrow(LogicException::class);
});

it('records the portal’s signed QR code only when it names this IRN and invoice, and prints it with the IRN on the invoice PDF', function () {
    // shaped like the portal's: a token whose payload's `data` is a JSON string naming the seller, the document number and the IRN (the signature is not checked here)
    $token = fn (array $data) => 'eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9.'.rtrim(strtr(base64_encode(json_encode(['data' => json_encode($data), 'iss' => 'NIC'])), '+/', '-_'), '=').'.c2lnbmF0dXJlLWJ5dGVz';
    $ours = ['SellerGstin' => gstinFor('24', 'ABCDE1234F'), 'BuyerGstin' => gstinFor('24', 'PQRSX5678K'), 'DocNo' => 'SI/AHD/26-27/001', 'DocTyp' => 'INV', 'DocDt' => '12/10/2026', 'Irn' => $this->irn];
    $input = ['irn' => $this->irn, 'ack_no' => '112010036000123', 'ack_date' => '2026-10-12 10:05'];

    $doc = ($this->service)(fn ($s, $by) => $s->prepare($this->invoice, 'einvoice', [], $by));
    $refused = function (array $extra) use ($doc, $input) {
        try {
            ($this->service)(fn ($s, $by) => $s->register($doc->fresh(), $input + $extra, $by));
        } catch (ValidationException $e) {
            return $e->errors()['signed_qr'][0] ?? 'refused for something else';
        }

        return null;
    };

    expect($refused(['signed_qr' => 'not a token']))->toContain('not the signed QR code')
        ->and($refused(['signed_qr' => $token(['Irn' => str_repeat('f', 64)] + $ours)]))->toContain('another IRN')
        ->and($refused(['signed_qr' => $token(['DocNo' => 'SI/AHD/26-27/002'] + $ours)]))->toContain('another invoice number')
        ->and($doc->fresh()->state)->toBe('prepared');                                               // nothing recorded while refused

    // recorded without it, then added once
    $registered = ($this->service)(fn ($s, $by) => $s->register($doc->fresh(), $input, $by));
    $withQr = ($this->service)(fn ($s, $by) => $s->addSignedQr($registered, $token($ours), $by));

    expect($withQr->signed_qr)->toBe($token($ours))
        ->and(fn () => ($this->service)(fn ($s, $by) => $s->addSignedQr($withQr, $token($ours), $by)))->toThrow(FieldRuleException::class)
        ->and(fn () => $withQr->forceFill(['signed_qr' => 'x.y.z'])->save())->toThrow(LogicException::class);   // the model refuses to change it

    // the invoice PDF: the IRN, the acknowledgement and the QR picture
    $html = ($this->do)(fn () => view('sales.invoice-pdf', app(SalesPdf::class)->invoiceData($this->invoice->fresh()))->render());

    expect($html)->toContain($this->irn)->toContain('112010036000123')->toContain('src="data:image/svg+xml;base64,')
        ->and($this->actingAs($this->accounts)->get(route('sales.invoices.pdf', $this->invoice->id))->assertOk()->headers->get('content-type'))->toBe('application/pdf');
});

it('records an e-way bill number and its validity', function () {
    $doc = ($this->service)(fn ($s, $by) => $s->prepare($this->invoice, 'ewaybill', $this->road, $by));

    expect(fn () => ($this->service)(fn ($s, $by) => $s->register($doc, ['ewb_no' => '12345', 'ewb_date' => '2026-10-12 11:00'], $by)))->toThrow(ValidationException::class);

    $registered = ($this->service)(fn ($s, $by) => $s->register($doc, ['ewb_no' => '1810 0123 4567', 'ewb_date' => '2026-10-12 11:00', 'valid_until' => '2026-10-13 23:59'], $by));

    expect($registered->ewb_no)->toBe('181001234567')->and($registered->valid_until->format('Y-m-d H:i'))->toBe('2026-10-13 23:59');
});

// ---- the page, permissions and the report -------------------------------------------------------------------------------------------------------------------

it('runs from the invoice’s GST page for Accounts, and only shows it to others', function () {
    Livewire::actingAs($this->accounts)->test(SalesInvoiceGst::class, ['invoice' => $this->invoice])->assertOk()
        ->assertSee('Ready: the invoice has everything the e-invoice portal asks for.')
        ->call('prepareEinvoice')->assertHasNoErrors()->assertSee('Download the JSON file')
        ->set('irn', $this->irn)->set('ackNo', '112010036000123')->set('ackDate', '2026-10-12T10:05')->call('registerEinvoice')->assertHasNoErrors()
        ->assertSee($this->irn)->assertSee('Registered on the portal')
        ->set('vehicleNo', 'GJ01AB1234')->call('prepareEwaybill')->assertHasNoErrors()
        ->set('ewbNo', '181001234567')->set('ewbDate', '2026-10-12T11:00')->call('registerEwaybill')->assertHasNoErrors()->assertSee('181001234567');

    // the salesperson who owns the invoice may see where it stands, not make or download files
    Livewire::actingAs($this->bde)->test(SalesInvoiceGst::class, ['invoice' => $this->invoice])->assertOk()->assertSee($this->irn)->assertDontSee('Make the e-invoice file')
        ->call('prepareEinvoice')->assertForbidden();

    $doc = GstDocument::withoutGlobalScopes(Tenancy::SCOPES)->where('kind', 'einvoice')->sole();
    $this->actingAs($this->bde)->get(route('sales.gst-documents.download', $doc->id))->assertForbidden();

    // the invoice's own page links to the GST page and shows what the portal gave
    Livewire::actingAs($this->bde)->test(SalesInvoiceShow::class, ['invoice' => $this->invoice->fresh()])->assertOk()
        ->assertSeeHtml(route('sales.invoices.gst', $this->invoice))->assertSee($this->irn)->assertSee('181001234567');
});

it('lists invoices that still need an IRN', function () {
    $rows = fn () => ($this->do)(function () {
        ($this->as)($this->accounts);
        $report = app(ReportCatalog::class)->find('gst-filing-status');

        return collect(iterator_to_array($report->rows(ReportInput::resolve($report, ['from' => '2026-10-01', 'to' => '2026-10-31'], $this->accounts), $this->accounts), false));
    });

    expect($rows())->toHaveCount(1)->and($rows()[0])->toMatchArray(['invoice_number' => 'SI/AHD/26-27/001', 'einvoice' => 'Not made', 'ewaybill' => 'Not made']);

    $doc = ($this->service)(fn ($s, $by) => $s->prepare($this->invoice, 'einvoice', [], $by));
    expect($rows()[0]['einvoice'])->toBe('File made');

    ($this->service)(fn ($s, $by) => $s->register($doc, ['irn' => $this->irn, 'ack_no' => '112010036000123', 'ack_date' => '2026-10-12 10:00'], $by));
    expect($rows())->toHaveCount(0);   // nothing left to file
});
