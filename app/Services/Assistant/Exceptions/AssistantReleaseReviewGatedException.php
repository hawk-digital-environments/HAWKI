<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use RuntimeException;

final class AssistantReleaseReviewGatedException extends RuntimeException implements AssistantExceptionInterface
{
    public static function forAssistant(int $assistantId): static
    {
        return new static(\sprintf(
            'Assistant %d release is gated by an approved review; use the review abort transition instead.',
            $assistantId,
        ));
    }
}
