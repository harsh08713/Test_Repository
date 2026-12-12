<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\ItemAlias;
use Illuminate\Support\Collection;

/**
 * Reads back what a scanner typed. A code is an item's **code** (or any alias the item answers to — a supplier's own barcode registered on the item), or `CODE|BATCH` for a batch. Everything is looked up
 * through the company-scoped models, so another company's item is "not found", never "found elsewhere"; the stock shown is only what the person's branches hold. Writes nothing.
 */
final class CodeResolver
{
    /** The longest text looked at; a scanner never sends more and a paste of a page should not become a query. */
    public const MAX_LENGTH = 100;

    /**
     * @return array{item: Item, batch: Batch|null, note: string|null}|null null when nothing answers to the code
     */
    public function resolve(string $scanned): ?array
    {
        $text = $this->clean($scanned);

        if ($text === '') {
            return null;
        }

        [$code, $batchNo] = array_pad(explode('|', $text, 2), 2, '');
        $item = $this->item(trim($code));

        if ($item === null) {
            return null;
        }

        $batch = null;
        $note = null;
        $batchNo = trim($batchNo);

        if ($batchNo !== '') {
            $batch = Batch::query()->where('item_id', $item->getKey())->where('batch_no', $batchNo)->first();
            $note = $batch === null ? "Batch {$batchNo} is not known for this item." : null;
        }

        return ['item' => $item, 'batch' => $batch, 'note' => $note];
    }

    /**
     * What is on hand of the item (of the batch, when one was scanned) at the branches the person works in.
     *
     * @return Collection<int, StockBalance>
     */
    public function stock(Item $item, ?Batch $batch = null): Collection
    {
        return StockBalance::query()->where('item_id', $item->getKey())->where('quantity', '>', 0)
            ->when($batch !== null, fn ($q) => $q->where('batch_id', $batch?->getKey()))
            ->with(['location:id,name', 'batch:id,batch_no,expiry_date,status'])
            ->orderBy('location_id')->orderBy('batch_key')->get();
    }

    /** Strip what a scanner adds (a carriage return, a tab) and anything that is not text, and cut it to a sane length. */
    public function clean(string $scanned): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', '', $scanned) ?? '';

        return trim(mb_substr($text, 0, self::MAX_LENGTH));
    }

    private function item(string $code): ?Item
    {
        if ($code === '') {
            return null;
        }

        $item = Item::query()->with('baseUnit:id,code,name')->where('code', $code)->first();

        if ($item !== null) {
            return $item;
        }

        return ItemAlias::query()->where('alias', $code)->first()?->item()->with('baseUnit:id,code,name')->first();
    }
}
