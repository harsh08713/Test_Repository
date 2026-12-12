<?php

namespace App\Modules\Accounting\Services;

use App\Models\User;
use App\Modules\Accounting\Models\FinancialYear;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Support\FinancialYear as YearMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The financial years the books are open for — the one door for them. The **first** year a company opens is where its books begin: opening balances are
 * dated on its first day and nothing may be dated before it. After that each year is opened in turn (the one after the latest), at most one year ahead of
 * today. Years follow the company's own start month (April by default). Years are never changed or removed; closing one is A4.
 *
 * Reads go straight to the company's rows (not through the tenant scope) because the poster and the voucher checks run where nobody may be signed in.
 */
final class FinancialYears
{
    /** @return Collection<int, FinancialYear> oldest first */
    public function all(int $companyId): Collection
    {
        return FinancialYear::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->orderBy('starts_on')->get();
    }

    public function first(int $companyId): ?FinancialYear
    {
        return FinancialYear::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->orderBy('starts_on')->first();
    }

    /** The day the books begin (the first year's first day), or null before any year is opened. */
    public function booksStart(int $companyId): ?string
    {
        return $this->first($companyId)?->starts_on->toDateString();
    }

    public function containing(int $companyId, string $date): ?FinancialYear
    {
        return FinancialYear::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)
            ->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->first();
    }

    /**
     * The year that would be opened next: the one after the latest; with none yet, the year containing `$firstOn` (default today).
     *
     * @return array{label: string, starts_on: string, ends_on: string}
     */
    public function next(int $companyId, ?string $firstOn = null): array
    {
        $latest = FinancialYear::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->orderByDesc('starts_on')->first();
        $startMonth = $this->startMonth($companyId);
        $day = $latest !== null ? CarbonImmutable::parse($latest->ends_on)->addDay() : CarbonImmutable::parse($firstOn ?? now()->toDateString());
        [$from, $to] = YearMath::range($day, $startMonth);

        return ['label' => self::label($from->year), 'starts_on' => $from->toDateString(), 'ends_on' => $to->toDateString()];
    }

    /**
     * The first years a company may begin its books with: this year and the two before it (books are usually started at the beginning of a year that has
     * already begun, from the balances the old books closed with).
     *
     * @return list<array{label: string, starts_on: string, ends_on: string}>
     */
    public function firstChoices(int $companyId): array
    {
        $startMonth = $this->startMonth($companyId);
        $choices = [];

        foreach ([0, 1, 2] as $back) {
            [$from, $to] = YearMath::range(CarbonImmutable::now()->subYears($back), $startMonth);
            $choices[] = ['label' => self::label($from->year), 'starts_on' => $from->toDateString(), 'ends_on' => $to->toDateString()];
        }

        return $choices;
    }

    /**
     * Open the next financial year (or, for a company with none, the first one, beginning on `$firstStartsOn` — one of firstChoices()).
     * The company's row is locked so two people opening a year at once open it once (the unique keys are the backstop).
     *
     * @throws FieldRuleException
     */
    public function open(int $companyId, User $actor, ?string $firstStartsOn = null): FinancialYear
    {
        return DB::transaction(function () use ($companyId, $actor, $firstStartsOn) {
            Company::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($companyId)->lockForUpdate()->firstOrFail();

            $isFirst = ! FinancialYear::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->exists();

            if ($isFirst) {
                $allowed = array_column($this->firstChoices($companyId), 'starts_on');

                if ($firstStartsOn === null || ! in_array($firstStartsOn, $allowed, true)) {
                    throw new FieldRuleException('Choose the year the books begin with: this financial year or one of the two before it.');
                }
            }

            $year = $this->next($companyId, $firstStartsOn);

            if ($year['starts_on'] > now()->addYear()->toDateString()) {
                throw new FieldRuleException("Financial year {$year['label']} is more than a year away: open it nearer the time.");
            }

            $made = new FinancialYear;
            $made->forceFill([
                'company_id' => $companyId, 'label' => $year['label'], 'starts_on' => $year['starts_on'], 'ends_on' => $year['ends_on'], 'created_by' => $actor->getKey(),
            ])->save();

            activity('financial_years')->causedBy($actor)->performedOn($made)->event('opened')
                ->withProperties(['label' => $year['label'], 'first' => $isFirst])->log($isFirst ? 'books begin' : 'year opened');

            return $made;
        }, 3);
    }

    /** "2026-27" for the year starting in 2026. */
    public static function label(int $startYear): string
    {
        return sprintf('%d-%02d', $startYear, ($startYear + 1) % 100);
    }

    private function startMonth(int $companyId): int
    {
        $month = (int) (Company::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($companyId)->value('financial_year_start_month') ?? 4);

        return $month >= 1 && $month <= 12 ? $month : 4;
    }
}
