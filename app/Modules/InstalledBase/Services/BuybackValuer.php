<?php

namespace App\Modules\InstalledBase\Services;

use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\Masters\Exceptions\RateNotFoundException;
use App\Modules\Masters\Services\RateService;
use App\Modules\Shared\Services\SettingsService;
use Carbon\CarbonInterface;

/**
 * What an old machine is worth to take back — a **suggestion**, the only place it is worked out (the offer form, the save and the report share it). A person may
 * offer more, with a reason; approval levels by amount then weigh the total.
 *
 *   base       = what the customer paid for it (the installed machine's purchase value), else today's list rate of the same product at the branch (RateService);
 *                neither → no suggestion
 *   residual % = start − yearly drop × full years since installation, never below the floor   (company settings buyback.*, default 60 − 8 × years, floor 5)
 *   condition  = A 100 %, B 80 %, C 60 %, D 35 %, not working 15 %
 *   value      = base × residual % × condition %, to the nearest rupee
 */
final class BuybackValuer
{
    public const CONDITION_PERCENT = ['a' => 100, 'b' => 80, 'c' => 60, 'd' => 35, 'dead' => 15];

    public function __construct(private readonly SettingsService $settings, private readonly RateService $rates) {}

    /**
     * @return array{base: string|null, base_source: string|null, residual_percent: int, condition_percent: int, value: string|null}
     */
    public function suggest(InstalledMachine $machine, string $condition, CarbonInterface $on, int $locationId): array
    {
        $base = $machine->purchase_value === null ? null : bcadd((string) $machine->purchase_value, '0', 2);
        $source = $base === null ? null : 'paid';

        if ($base === null && $machine->item_id !== null) {
            try {
                $item = $machine->item()->first(['id', 'base_unit_id']);
                $base = $item === null ? null : bcadd($this->rates->getRate((int) $item->id, $locationId, (int) $item->base_unit_id, $on)->rate, '0', 2);
                $source = $base === null ? null : 'list';
            } catch (RateNotFoundException|\InvalidArgumentException) {
                $base = null;
            }
        }

        $companyId = (int) $machine->company_id;
        $residual = self::residualPercent(
            (int) floor((float) $machine->ageYears($on)),
            (int) $this->settings->get('buyback.start_percent', $companyId),
            (int) $this->settings->get('buyback.yearly_drop', $companyId),
            (int) $this->settings->get('buyback.floor_percent', $companyId),
        );
        $conditionPercent = self::CONDITION_PERCENT[$condition] ?? 0;

        return [
            'base' => $base, 'base_source' => $source, 'residual_percent' => $residual, 'condition_percent' => $conditionPercent,
            'value' => $base === null ? null : self::value($base, $residual, $conditionPercent),
        ];
    }

    /** start − drop × years, never below the floor (and never above 100). */
    public static function residualPercent(int $fullYears, int $start, int $drop, int $floor): int
    {
        return max(min($floor, 100), min(100, $start - $drop * max(0, $fullYears)));
    }

    /** base × residual % × condition %, half up to the rupee. */
    public static function value(string $base, int $residualPercent, int $conditionPercent): string
    {
        $exact = bcdiv(bcmul(bcmul($base, (string) $residualPercent, 4), (string) $conditionPercent, 4), '10000', 4);

        return bcadd(bcadd($exact, '0.5', 0), '0', 2);
    }
}
