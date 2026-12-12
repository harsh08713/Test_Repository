<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Modules\Sales\Models\GstDocument;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hands over a GST file exactly as it was made (the bytes kept with it), for upload on the government portal. Needs the invoice and `sales_invoice.gst_file`; the document is found through
 * the company- and branch-scoped model, so another company's or branch's file is "not found".
 */
class GstDocumentDownloadController
{
    public function __invoke(int $document): Response
    {
        $doc = GstDocument::query()->with('invoice')->findOrFail($document);
        Gate::authorize('view', $doc->invoice);
        abort_unless(Auth::user()?->can('sales_invoice.gst_file') === true, 403);

        $name = ($doc->kind === 'einvoice' ? 'einvoice-' : 'ewaybill-').Str::slug(str_replace('/', '-', (string) $doc->invoice?->invoice_number), '-', null).'.json';

        return response($doc->payload, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
