<?php

namespace App\Modules\Calls\Services;

use App\Modules\Shared\Services\SettingsService;

/** The company's call settings, read in one place (company settings → Calls). */
final class CallSettings
{
    public function __construct(private readonly SettingsService $settings) {}

    /** How many days a missed call stays on the call-back list (1–30). */
    public function windowDays(?int $companyId = null): int
    {
        return max(1, min(30, (int) $this->settings->get('calls.missed_window_days', $companyId)));
    }
}
