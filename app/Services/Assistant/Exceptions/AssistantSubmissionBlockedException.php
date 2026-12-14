<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use RuntimeException;

final class AssistantSubmissionBlockedException extends RuntimeException implements AssistantExceptionInterface
{
    public function __construct(
        public readonly string $reason,
        string $message = '',
    ) {
        parent::__construct($message);
    }

    public static function forReason(string $reason): static
    {
        return new static(
            $reason,
            \sprintf('User is blocked from assistant creation and release submission: %s', $reason),
        );
    }
}
