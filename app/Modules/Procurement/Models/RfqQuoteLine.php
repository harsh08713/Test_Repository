<?php

namespace App\Modules\Procurement\Models;

use App\Modules\Procurement\Policies\RfqChildPolicy;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One price a supplier quoted for one line of a request (per unit of the line, before GST), with its lead time. Never edited: recording the supplier's quotation
 * again replaces its lines (the audit log keeps the old prices), and only while the request is sent.
 *
 * @property int $rfq_supplier_id
 * @property int $rfq_item_id
 * @property string $rate
 * @property int|null $lead_time_days
 */
#[UsePolicy(RfqChildPolicy::class)]
class RfqQuoteLine extends TenantModel
{
    use ValidatesParentCompany;

    protected $attributes = [];

    protected static function booted(): void
    {
        $sent = function (self $line): void {
            $state = DB::table('rfq_suppliers as s')->join('rfqs as r', 'r.id', '=', 's.rfq_id')->where('s.id', $line->rfq_supplier_id)->value('r.state');

            if ($state !== 'sent') {
                throw new LogicException('Quoted prices are recorded only while the request for quotation is with the suppliers.');
            }
        };

        static::creating($sent);
        static::deleting($sent);
        static::updating(fn () => throw new LogicException('A quoted price is never edited: record the quotation again.'));
    }

    protected function casts(): array
    {
        return ['rate' => 'decimal:4', 'lead_time_days' => 'integer'];
    }

    /** @return BelongsTo<RfqSupplier, $this> */
    public function rfqSupplier(): BelongsTo
    {
        return $this->belongsTo(RfqSupplier::class);
    }

    /** @return BelongsTo<RfqItem, $this> */
    public function rfqItem(): BelongsTo
    {
        return $this->belongsTo(RfqItem::class);
    }

    protected function companyScopedParents(): array
    {
        return ['rfq_supplier_id' => RfqSupplier::class, 'rfq_item_id' => RfqItem::class];
    }

    protected function auditLogName(): string
    {
        return 'rfq_quote_lines';
    }
}
