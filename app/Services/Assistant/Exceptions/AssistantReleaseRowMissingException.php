<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use RuntimeException;

final class AssistantReleaseRowMissingException extends RuntimeException implements AssistantExceptionInterface
{
    public static function forAssistant(int $assistantId): static
    {
        return new static(\sprintf('Assistant %d has no published release row.', $assistantId));
    }
}
