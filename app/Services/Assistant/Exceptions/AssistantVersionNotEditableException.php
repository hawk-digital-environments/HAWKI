<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use App\Models\Assistants\AssistantVersion;

final class AssistantVersionNotEditableException extends AssistantUnprocessableException
{
    public static function forVersion(AssistantVersion $version): self
    {
        return new self(\sprintf(
            'Only draft content rows are editable; row %d is in release_state "%s".',
            $version->getKey(),
            $version->release_state->value,
        ));
    }
}
