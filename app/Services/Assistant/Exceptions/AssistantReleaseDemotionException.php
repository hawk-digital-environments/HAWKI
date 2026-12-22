<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

final class AssistantReleaseDemotionException extends AssistantUnprocessableException
{
    public static function forAssistant(int $assistantId): self
    {
        return new self(\sprintf(
            'Assistant %d has a public release; a private target would demote it. Unpublish (organization admin) is the only demotion.',
            $assistantId,
        ));
    }
}
