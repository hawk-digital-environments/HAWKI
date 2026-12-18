<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

final class AssistantReleaseReviewGatedException extends AssistantUnprocessableException
{
    public static function forAssistant(int $assistantId): self
    {
        return new self(\sprintf(
            'Assistant %d release is gated by an approved review; use the review abort transition instead.',
            $assistantId,
        ));
    }
}
