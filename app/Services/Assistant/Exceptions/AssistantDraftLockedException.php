<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use App\Services\Assistant\Values\AssistantLockReason;

final class AssistantDraftLockedException extends AssistantUnprocessableException
{
    public function __construct(
        public readonly AssistantLockReason $reason,
        string $message = '',
    ) {
        parent::__construct($message);
    }

    public static function forReason(AssistantLockReason $reason): self
    {
        return new self($reason, \sprintf('Assistant draft is locked (%s) and cannot be modified.', $reason->value));
    }
}
