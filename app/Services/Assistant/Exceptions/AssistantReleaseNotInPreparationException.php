<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

final class AssistantReleaseNotInPreparationException extends AssistantUnprocessableException
{
    public static function forAssistant(int $assistantId): self
    {
        return new self(\sprintf('Assistant %d has no release currently in preparation.', $assistantId));
    }
}
