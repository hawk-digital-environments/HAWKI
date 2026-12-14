<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

final class AssistantHandleImmutableException extends AssistantUnprocessableException
{
    public static function forAssistant(int $assistantId, string $handle): self
    {
        return new self(\sprintf(
            'Assistant %d: the handle "%s" is already set and can never be reassigned; renaming means creating a new assistant.',
            $assistantId,
            $handle,
        ));
    }
}
