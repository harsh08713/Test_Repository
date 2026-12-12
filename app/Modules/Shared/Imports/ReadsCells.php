<?php

namespace App\Modules\Shared\Imports;

use Illuminate\Support\Carbon;
use Normalizer;

/**
 * Reading spreadsheet cells the way people type them, for import sessions: names compared ignoring capitals, accents and
 * extra spaces; a date as DD-MM-YYYY, YYYY-MM-DD or an Excel date number; an amount with "₹", "Rs." or thousands commas;
 * yes / no; a list separated by ";" or new lines.
 */
trait ReadsCells
{
    /** Names are compared ignoring capitals, accents and extra spaces. */
    protected function identity(string $text): string
    {
        $text = Normalizer::normalize(trim($text), Normalizer::FORM_D) ?: trim($text);
        $text = preg_replace('/\p{Mn}+/u', '', $text) ?? $text;

        return mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** A day as YYYY-MM-DD, or null when the text is not a real date (31-02-2026 is refused, never rolled over to March). */
    protected function day(string $value): ?string
    {
        $value = trim($value);

        // Excel keeps a date as the number of days since 30 Dec 1899.
        if (preg_match('/^\d{5}(\.0+)?$/', $value) === 1 && (int) $value >= 20000 && (int) $value <= 80000) {
            return Carbon::create(1899, 12, 30)->addDays((int) $value)->toDateString();
        }

        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'd.m.Y'] as $format) {
            if (Carbon::hasFormat($value, $format)) {
                $moment = Carbon::createFromFormat('!'.$format, $value);

                return $moment !== null && $moment->format($format) === $value ? $moment->toDateString() : null;
            }
        }

        return null;
    }

    /** An amount or quantity as plain digits: "₹ 1,25,000.50" → "125000.50". Anything that is still not a number is left for the validator to refuse. */
    protected function number(string $value): string
    {
        return (string) preg_replace('/[₹\s,]|(?i:rs\.?)|(?i:inr)/u', '', $value);
    }

    /** Yes / No as people write it; null for anything else (blank included). */
    protected function yesNo(string $value): ?bool
    {
        return match ($this->identity($value)) {
            'yes', 'y', 'true', '1' => true,
            'no', 'n', 'false', '0' => false,
            default => null,
        };
    }

    /**
     * "a; b ; c" (or one per line) → ['a', 'b', 'c'], blanks dropped.
     *
     * @return list<string>
     */
    protected function listOf(string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[;\n]/u', $value) ?: []), fn (string $part) => $part !== ''));
    }

    /**
     * The validation messages of a refused row, once each.
     *
     * @param  array<string, array<int, string>>  $errors
     * @return list<string>
     */
    protected function messages(array $errors): array
    {
        return array_values(array_unique(collect($errors)->flatten()->map(fn ($m) => (string) $m)->all()));
    }
}
