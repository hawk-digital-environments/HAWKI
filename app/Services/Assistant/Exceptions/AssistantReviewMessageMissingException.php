<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use RuntimeException;

final class AssistantReviewMessageMissingException extends RuntimeException implements AssistantExceptionInterface
{
    public static function forReview(int $reviewId): static
    {
        return new static(\sprintf('Review %d cannot be denied without a non-empty message.', $reviewId));
    }
}
