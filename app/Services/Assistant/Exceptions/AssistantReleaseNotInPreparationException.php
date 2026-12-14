<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use RuntimeException;

final class AssistantReleaseNotInPreparationException extends RuntimeException implements AssistantExceptionInterface
{
    public static function forAssistant(int $assistantId): static
    {
        return new static(\sprintf('Assistant %d has no release currently in preparation.', $assistantId));
    }
}
