<?php

namespace App\Modules\Documents\Services;

use App\Modules\Documents\Contracts\FileScanner;

/** The default: no scanner is connected, so nothing is scanned — and that is recorded, never passed off as "clean". */
final class NoFileScanner implements FileScanner
{
    public function scan(string $absolutePath): string
    {
        return self::NOT_SCANNED;
    }

    public function connected(): bool
    {
        return false;
    }
}
