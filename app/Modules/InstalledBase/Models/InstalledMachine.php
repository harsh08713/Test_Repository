<?php

namespace App\Modules\InstalledBase\Models;

use App\Modules\InstalledBase\Policies\InstalledMachinePolicy;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A machine at a customer's site (HC2): ours or another make, with its serial number, when it was installed, what was paid for it, its warranty and its CMC / AMC
 * cover. Kept by InstalledBaseService; it is bought back only through an accepted upgrade offer. A machine that has left service (bought back, replaced,
 * scrapped) does not come back. Never deleted.
 *
 * @property int $location_id
 * @property int $customer_ledger_id
 * @property int|null $item_id
 * @property string $description
 * @property string|null $make
 * @property string|null $model
 * @property string|null $serial_no
 * @property bool $supplied_by_us
 * @property string|null $department
 * @property Carbon $installed_on
 * @property string|null $purchase_value
 * @property Carbon|null $warranty_until
 * @property string $cover_kind none|amc|cmc
 * @property Carbon|null $cover_until
 * @property string $state in_use|not_working|bought_back|replaced|scrapped
 * @property Carbon|null $retired_on
 * @property string|null $retired_note
 */
#[UsePolicy(InstalledMachinePolicy::class)]
class InstalledMachine extends TenantModel
{
    use BelongsToLocation, ValidatesParentCompany;

    public const STATES = ['in_use' => 'In use', 'not_working' => 'Not working', 'bought_back' => 'Bought back', 'replaced' => 'Replaced', 'scrapped' => 'Scrapped'];

    /** In service at the customer: these can be offered an upgrade and bought back. */
    public const IN_SERVICE = ['in_use', 'not_working'];

    public const COVER_KINDS = ['none' => 'No contract', 'amc' => 'AMC (maintenance)', 'cmc' => 'CMC (comprehensive)'];

    protected $attributes = ['state' => 'in_use', 'cover_kind' => 'none', 'supplied_by_us' => false];

    protected static function booted(): void
    {
        static::updating(function (self $machine) {
            if (! in_array((string) $machine->getRawOriginal('state'), self::IN_SERVICE, true) && $machine->isDirty('state')) {
                throw new LogicException('A machine that has left service (bought back, replaced or scrapped) does not come back.');
            }
        });

        static::deleting(fn () => throw new LogicException('An installed machine is never deleted: record it as replaced or scrapped instead.'));
    }

    protected function casts(): array
    {
        return [
            'supplied_by_us' => 'boolean', 'installed_on' => 'date:Y-m-d', 'purchase_value' => 'decimal:2', 'warranty_until' => 'date:Y-m-d', 'cover_until' => 'date:Y-m-d',
            'retired_on' => 'date:Y-m-d',
        ];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'customer_ledger_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return HasMany<UpgradeOfferBuyback, $this> */
    public function buybacks(): HasMany
    {
        return $this->hasMany(UpgradeOfferBuyback::class)->orderByDesc('id');
    }

    public function inService(): bool
    {
        return in_array($this->state, self::IN_SERVICE, true);
    }

    /** Full years and tenths since it was installed, as of `$on`. */
    public function ageYears(CarbonInterface $on): string
    {
        $days = max(0, (int) $this->installed_on->diffInDays($on, false));

        return bcdiv((string) $days, '365.25', 1);
    }

    /** "Siemens Mobilett, s/n X123, installed 2019" — what an offer copies. */
    public function label(): string
    {
        $what = trim(implode(' ', array_filter([$this->description, $this->make && ! str_contains($this->description, $this->make) ? "({$this->make}".($this->model ? " {$this->model}" : '').')' : null])));

        return $what.($this->serial_no ? ", s/n {$this->serial_no}" : '').', installed '.$this->installed_on->format('M Y');
    }

    /** The day the later of its warranty and its contract cover ends — or null when it has neither. */
    public function coveredUntil(): ?Carbon
    {
        $dates = array_filter([$this->warranty_until, $this->cover_kind !== 'none' ? $this->cover_until : null]);

        return $dates === [] ? null : max($dates);
    }

    /**
     * Machines in service whose warranty or contract cover ends within `$days` days (from today, not already over) — the moment to talk about a renewal or a
     * new machine. The list's "Cover ending" filter and the Today tile share it.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCoverEnding(Builder $query, CarbonInterface $today, int $days = 60): Builder
    {
        $from = $today->copy()->startOfDay()->toDateString();
        $to = $today->copy()->startOfDay()->addDays($days)->toDateString();

        return $query->whereIn('installed_machines.state', self::IN_SERVICE)->where(fn (Builder $q) => $q
            ->whereBetween('installed_machines.warranty_until', [$from, $to])
            ->orWhere(fn (Builder $c) => $c->where('installed_machines.cover_kind', '!=', 'none')->whereBetween('installed_machines.cover_until', [$from, $to])));
    }

    /**
     * Machines in service installed at least `$years` years ago — candidates for an upgrade.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOlderThan(Builder $query, CarbonInterface $today, int $years): Builder
    {
        return $query->whereIn('installed_machines.state', self::IN_SERVICE)->where('installed_machines.installed_on', '<=', $today->copy()->subYears($years)->toDateString());
    }

    protected function companyScopedParents(): array
    {
        return ['customer_ledger_id' => Ledger::class, 'item_id' => Item::class];
    }
}
