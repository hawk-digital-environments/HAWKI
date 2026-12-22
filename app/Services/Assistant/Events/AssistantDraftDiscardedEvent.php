<?php

declare(strict_types=1);

namespace App\Services\Assistant\Events;

use App\Models\Assistants\Assistant;
use Illuminate\Foundation\Events\Dispatchable;

readonly class AssistantDraftDiscardedEvent
{
    use Dispatchable;

    public function __construct(
        public Assistant $assistant,
        public int $discardedVersionId,
    ) {
    }
}
