<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use App\Services\Assistant\Values\AssistantReleaseState;

final class AssistantDraftNotDiscardableException extends AssistantUnprocessableException
{
    public static function forState(AssistantReleaseState $state): self
    {
        return new self(\sprintf(
            'Only draft content rows can be discarded; got release_state "%s".',
            $state->value,
        ));
    }
}
