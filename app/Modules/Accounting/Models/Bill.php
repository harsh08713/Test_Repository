<?php

namespace App\Modules\Accounting\Models;

use App\Models\User;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A bill (A2): an amount a customer owes us (**receivable** — an issued sales invoice, or a bill entered on a voucher line) or we owe a supplier (**payable** — a
 * bill entered on a voucher line: a purchase booked by journal, an opening bill). What is still due is its amount less the money set against it
 * (`bill_allocations`), worked out only by `Outstanding`. Made only by `BillBook`, once per invoice and per voucher line; its facts never change — only
 * `cancelled_at` (its invoice was cancelled, or the voucher that entered it reversed) and the overdue notice stamp are set later. Never deleted.
 *
 * @property int $id
 * @property int $company_id
 * @property int $location_id
 * @property int $ledger_id
 * @property string $side receivable|payable
 * @property string $bill_number
 * @property Carbon $bill_date
 * @property Carbon $due_date
 * @property string $amount
 * @property int|null $sales_invoice_id
 * @property int|null $voucher_line_id
 * @property int|null $salesperson_id
 * @property bool $is_opening
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property Carbon|null $overdue_notified_at
 */
#[Fillable([])]
class Bill extends Model
{
    use BelongsToCompany, BelongsToLocation;

    public const RECEIVABLE = 'receivable';

    public const PAYABLE = 'payable';

    /** What may still change on a bill once it is made. */
    private const MOVING_COLUMNS = ['cancelled_at', 'cancel_reason', 'overdue_notified_at', 'updated_at'];

    protected static function booted(): void
    {
        static::updating(function (self $bill) {
            if (array_diff(array_keys($bill->getDirty()), self::MOVING_COLUMNS) !== []) {
                throw new LogicException('A bill never changes: cancel it (with its invoice or voucher) and enter it again.');
            }

            if ($bill->getRawOriginal('cancelled_at') !== null && $bill->isDirty('cancelled_at')) {
                throw new LogicException('A cancelled bill stays cancelled.');
            }
        });

        static::deleting(fn () => throw new LogicException('A bill is never deleted: it is cancelled.'));
    }

    protected function casts(): array
    {
        return [
            'bill_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'amount' => 'decimal:2', 'is_opening' => 'boolean',
            'cancelled_at' => 'datetime', 'overdue_notified_at' => 'datetime',
        ];
    }

    public static function sideOf(Ledger $ledger): ?string
    {
        return match ($ledger->ledger_type->value) {
            'customer' => self::RECEIVABLE,
            'supplier' => self::PAYABLE,
            default => null,
        };
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** Where it came from, in words: "Invoice", "Opening bill", "Journal JV/AHD/26-27/00012". */
    public function originLabel(): string
    {
        return match (true) {
            $this->sales_invoice_id !== null => 'Sales invoice',
            $this->is_opening => 'Opening bill',
            default => 'Entered on a voucher',
        };
    }

    /**
     * Live (not cancelled) bills: the only ones anything is due on.
     *
     * @param  Builder<self>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereNull('bills.cancelled_at');
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    /** @return BelongsTo<SalesInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    /** @return BelongsTo<VoucherLine, $this> */
    public function voucherLine(): BelongsTo
    {
        return $this->belongsTo(VoucherLine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class, 'salesperson_id');
    }

    /** @return HasMany<BillAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(BillAllocation::class)->orderBy('allocated_on')->orderBy('id');
    }
}
