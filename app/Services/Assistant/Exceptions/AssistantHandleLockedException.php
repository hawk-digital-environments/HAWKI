<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use App\Services\Assistant\Values\AssistantLockReason;

/**
 * The identity's handle is frozen: a release is pending (review or pipeline)
 * or a release row exists. The reason names which (`01-01-contracts`).
 */
final class AssistantHandleLockedException extends AssistantUnprocessableException
{
    public function __construct(
        public readonly AssistantLockReason $reason,
        string $message = '',
    ) {
        parent::__construct($message);
    }

    public static function forReason(AssistantLockReason $reason): self
    {
        return new self($reason, \sprintf('Assistant handle is locked (%s) and cannot be changed.', $reason->value));
    }
}
