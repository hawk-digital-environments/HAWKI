<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

final class AssistantReviewMessageMissingException extends AssistantUnprocessableException
{
    public static function forReview(int $reviewId): self
    {
        return new self(\sprintf('Review %d cannot be denied without a non-empty message.', $reviewId));
    }
}
