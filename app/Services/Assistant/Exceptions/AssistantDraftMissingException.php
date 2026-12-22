<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

final class AssistantDraftMissingException extends AssistantUnprocessableException
{
    public static function forAssistant(int $assistantId): self
    {
        return new self(\sprintf('Assistant %d has no draft content row.', $assistantId));
    }
}
