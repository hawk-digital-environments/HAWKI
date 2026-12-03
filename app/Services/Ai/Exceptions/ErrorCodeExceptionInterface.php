<?php

declare(strict_types=1);

namespace App\Services\Ai\Exceptions;

use App\Services\Ai\Values\ClientErrorCode;

/** An exception whose client-facing failure is a stable {@see ClientErrorCode} the
 *  frontend translates; the exception message stays log-only (see {@see ClientErrorCode}). */
interface ErrorCodeExceptionInterface extends \Throwable
{
    public function errorCode(): ClientErrorCode;
}
