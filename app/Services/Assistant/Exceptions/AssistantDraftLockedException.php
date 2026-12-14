<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

final class AssistantDraftLockedException extends AssistantUnprocessableException
{
    public function __construct(
        public readonly string $reason,
        string $message = '',
    ) {
        parent::__construct($message);
    }

    /** @param 'review_pending'|'release_in_preparation' $reason */
    public static function forReason(string $reason): self
    {
        return new self($reason, \sprintf('Assistant draft is locked (%s) and cannot be modified.', $reason));
    }
}
