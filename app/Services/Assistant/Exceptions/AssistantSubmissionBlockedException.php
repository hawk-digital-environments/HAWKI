<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class AssistantSubmissionBlockedException extends AccessDeniedHttpException implements AssistantExceptionInterface
{
    public function __construct(
        public readonly string $reason,
        string $message = '',
    ) {
        parent::__construct($message);
    }

    public static function forReason(string $reason): self
    {
        return new self($reason, \sprintf('User is blocked from assistant creation and release submission: %s', $reason));
    }
}
