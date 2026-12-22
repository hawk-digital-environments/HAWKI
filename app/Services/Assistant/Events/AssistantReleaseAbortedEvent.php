<?php

declare(strict_types=1);

namespace App\Services\Assistant\Events;

use App\Models\Assistants\Assistant;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

readonly class AssistantReleaseAbortedEvent
{
    use Dispatchable;

    public function __construct(
        public Assistant $assistant,
        public int $abortedVersionId,
        public ?User $actor = null,
    ) {
    }
}
