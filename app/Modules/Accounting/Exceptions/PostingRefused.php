<?php

namespace App\Modules\Accounting\Exceptions;

use RuntimeException;

/** A voucher that may not be posted now (its books are locked, an account is frozen, it does not balance). The message is for the person who reads the voucher. */
class PostingRefused extends RuntimeException {}
