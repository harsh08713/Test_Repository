<?php

namespace App\Modules\Documents\Contracts;

/**
 * Where a virus / malware scanner plugs in (brief §6.9). `DocumentService` asks it about every uploaded file before keeping it: `infected` refuses the file (and removes it), `clean` and
 * `not_scanned` keep it and record the answer on the version. The default (`NoFileScanner`) scans nothing and says so — the page shows "not scanned"; an installation binds a real one
 * (ClamAV, a cloud scanner) in a service provider. A scanner that fails to answer must say `not_scanned`, never `clean`.
 */
interface FileScanner
{
    public const CLEAN = 'clean';

    public const INFECTED = 'infected';

    public const NOT_SCANNED = 'not_scanned';

    /** @return self::CLEAN|self::INFECTED|self::NOT_SCANNED */
    public function scan(string $absolutePath): string;

    /** Is a real scanner behind this (shown on the upload form, so nobody assumes files are scanned when they are not)? */
    public function connected(): bool;
}
