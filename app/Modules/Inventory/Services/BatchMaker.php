<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\Batch;
use App\Modules\Masters\Models\Item;
use DateTimeImmutable;
use Illuminate\Validation\ValidationException;

/**
 * The batch that goods made or processed for us go into: found by its number, or made with its dates. Null for an item that is not tracked by batch. An item that expires needs an expiry date,
 * and a batch number that already exists must carry the same expiry. Production output and job work receipts both use it.
 */
final class BatchMaker
{
    /**
     * @param  array<string, mixed>  $input  batch_no, mfg_date, expiry_date
     *
     * @throws ValidationException
     */
    public function forReceipt(Item $item, array $input): ?Batch
    {
        if ($item->tracking !== 'batch') {
            return null;
        }

        $no = strtoupper(trim((string) ($input['batch_no'] ?? '')));
        $expiry = trim((string) ($input['expiry_date'] ?? ''));
        $mfg = trim((string) ($input['mfg_date'] ?? ''));

        if ($no === '' || mb_strlen($no) > 40) {
            throw ValidationException::withMessages(['batch_no' => "{$item->name} is tracked by batch: enter the batch number."]);
        }

        if ($item->has_expiry && $expiry === '') {
            throw ValidationException::withMessages(['expiry_date' => "{$item->name} expires: enter the expiry date."]);
        }

        foreach (['mfg_date' => $mfg, 'expiry_date' => $expiry] as $field => $value) {
            if ($value !== '' && (($d = DateTimeImmutable::createFromFormat('!Y-m-d', $value)) === false || $d->format('Y-m-d') !== $value)) {
                throw ValidationException::withMessages([$field => 'Enter a valid date.']);
            }
        }

        $batch = Batch::query()->where('item_id', $item->getKey())->where('batch_no', $no)->first();

        if ($batch !== null) {
            if ($expiry !== '' && $batch->expiry_date?->toDateString() !== $expiry) {
                throw ValidationException::withMessages(['expiry_date' => "Batch {$no} already exists with a different expiry date."]);
            }

            return $batch;
        }

        $batch = new Batch;
        $batch->forceFill([
            'company_id' => (int) $item->company_id, 'item_id' => $item->getKey(), 'batch_no' => $no, 'mfg_date' => $mfg === '' ? now()->toDateString() : $mfg,
            'expiry_date' => $expiry === '' ? null : $expiry, 'status' => 'active',
        ])->save();

        return $batch;
    }
}
