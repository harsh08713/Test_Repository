<?php

namespace App\Modules\Calls\Support;

use App\Modules\Shared\Rules\IndianMobile;

/**
 * A number as a call log keeps it, so that the same number is always written the same way (the call-back list and the lead match compare them): an
 * Indian mobile as its bare ten digits — the way a lead's mobile is kept — and anything else (a landline, a number abroad) as its digits, with a
 * leading + when it had one.
 */
final class PhoneNumber
{
    public static function normalise(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $mobile = IndianMobile::normalise($value);

        if ($mobile !== null) {
            return $mobile;
        }

        $plain = (string) preg_replace('/[\s\-().\/]/', '', $value);

        return preg_match('/^\+?\d{5,15}$/', $plain) === 1 ? $plain : null;
    }

    /** What a tel: link dials: +91 before a ten-digit mobile, the number as kept otherwise. */
    public static function dial(string $phone): string
    {
        return preg_match('/^\d{10}$/', $phone) === 1 ? '+91'.$phone : $phone;
    }

    /** "98250 12345" for a mobile, the number as kept otherwise. */
    public static function display(string $phone): string
    {
        return preg_match('/^\d{10}$/', $phone) === 1 ? substr($phone, 0, 5).' '.substr($phone, 5) : $phone;
    }
}
