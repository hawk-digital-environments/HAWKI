<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use App\Services\Assistant\Values\AssistantReleaseState;
use RuntimeException;

final class AssistantDraftNotDiscardableException extends RuntimeException implements AssistantExceptionInterface
{
    public static function forState(AssistantReleaseState $state): static
    {
        return new static(\sprintf(
            'Only draft content rows can be discarded; got release_state "%s".',
            $state->value,
        ));
    }
}
