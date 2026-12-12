<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\Batch;
use App\Modules\Masters\Models\Item;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Collection;
use Picqer\Barcode\BarcodeGeneratorSVG;

/**
 * What goes on a printed label, and the barcode and QR picture of it.
 *
 * A label carries one **payload**: an item's label the item's code, a batch's label `CODE|BATCH`, which `CodeResolver` reads back when it is scanned. Code 128 is printed when the text is plain
 * printable ASCII (what a keyboard-style scanner types); the QR is always printed, so a label still works for a phone camera when a batch number has a character a linear barcode cannot hold.
 * An item with no code has nothing to print and is left out (the screen says so). Nothing is stored or changed by printing.
 */
final class LabelCodes
{
    /** The most labels one print makes (an item × its copies), so a click cannot ask for a thousand pages. */
    public const MAX_LABELS = 200;

    /** @var int the longest text a Code 128 barcode is made for */
    private const BARCODE_MAX = 60;

    /** Can this text be printed as a Code 128 barcode (plain printable ASCII, not empty, not too long)? */
    public function barcodeable(string $text): bool
    {
        return preg_match('/^[\x20-\x7E]{1,'.self::BARCODE_MAX.'}$/', $text) === 1;
    }

    /** An `<img src>` for the Code 128 barcode of the text, or null when it cannot be one. */
    public function barcodeUri(string $text): ?string
    {
        if (! $this->barcodeable($text)) {
            return null;
        }

        $generator = new BarcodeGeneratorSVG;

        return $this->uri($generator->getBarcode($text, $generator::TYPE_CODE_128, 2, 60));
    }

    /** An `<img src>` for the QR code of the text. */
    public function qrUri(string $text): string
    {
        return $this->uri((new Writer(new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd)))->writeString($text));
    }

    public function itemPayload(Item $item): ?string
    {
        $code = trim((string) $item->code);

        return $code === '' ? null : $code;
    }

    public function batchPayload(Item $item, Batch $batch): ?string
    {
        $code = $this->itemPayload($item);

        return $code === null ? null : $code.'|'.$batch->batch_no;
    }

    /**
     * One label per item that has a code.
     *
     * @param  Collection<int, Item>  $items
     * @return array{labels: list<array<string, mixed>>, skipped: list<string>}
     */
    public function forItems(Collection $items): array
    {
        $labels = [];
        $skipped = [];

        foreach ($items as $item) {
            $payload = $this->itemPayload($item);

            if ($payload === null) {
                $skipped[] = $item->name;

                continue;
            }

            $labels[] = ['title' => $item->name, 'code' => $payload, 'detail' => $item->baseUnit !== null ? 'Unit: '.$item->baseUnit->code : null, 'payload' => $payload,
                'barcode' => $this->barcodeUri($payload), 'qr' => $this->qrUri($payload)];
        }

        return ['labels' => $labels, 'skipped' => $skipped];
    }

    /**
     * One label per batch whose item has a code.
     *
     * @param  Collection<int, Batch>  $batches
     * @return array{labels: list<array<string, mixed>>, skipped: list<string>}
     */
    public function forBatches(Collection $batches): array
    {
        $labels = [];
        $skipped = [];

        foreach ($batches as $batch) {
            $item = $batch->item;
            $payload = $this->batchPayload($item, $batch);

            if ($payload === null) {
                $skipped[] = $item->name.' — batch '.$batch->batch_no;

                continue;
            }

            $detail = 'Batch '.$batch->batch_no.($batch->expiry_date !== null ? ' · Exp '.$batch->expiry_date->format('d-m-Y') : '');

            $labels[] = ['title' => $item->name, 'code' => $payload, 'detail' => $detail, 'payload' => $payload, 'barcode' => $this->barcodeUri($payload), 'qr' => $this->qrUri($payload)];
        }

        return ['labels' => $labels, 'skipped' => $skipped];
    }

    /** An SVG as a data address: it is shown by an `<img>`, so it can never run a script, and the same markup serves the page and the PDF. */
    private function uri(string $svg): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
