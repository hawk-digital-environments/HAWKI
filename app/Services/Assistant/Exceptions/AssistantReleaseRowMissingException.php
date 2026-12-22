<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

final class AssistantReleaseRowMissingException extends AssistantUnprocessableException
{
    public static function forAssistant(int $assistantId): self
    {
        return new self(\sprintf('Assistant %d has no published release row.', $assistantId));
    }
}
