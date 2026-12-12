<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Models\User;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Models\DocumentVersion;
use App\Modules\Documents\Services\DocumentAccess;
use App\Modules\Documents\Services\DocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Hands over one version of a document to someone who may see it (`DocumentAccess::sees` — the record decides) — always as a download, never shown in the page, with the browser told not
 * to guess its type. The document is found through the company-scoped model, so another company's is "not found"; a removed one is "not found" too.
 */
class DocumentDownloadController
{
    public function __invoke(Request $request, int $document, int $version, DocumentAccess $access): StreamedResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $doc = Document::query()->whereNull('removed_at')->findOrFail($document);
        abort_unless($access->sees($user, $doc), 403);

        $file = DocumentVersion::query()->where('document_id', $doc->id)->where('version', $version)->firstOrFail();
        abort_unless(Storage::disk(DocumentService::DISK)->exists($file->path), 404);

        return Storage::disk(DocumentService::DISK)->download($file->path, $file->name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
