<?php

declare(strict_types=1);

namespace App\Services\Assistant\Events;

use App\Models\Assistants\AssistantVersion;
use Illuminate\Foundation\Events\Dispatchable;

readonly class AssistantReleasePublishedEvent
{
    use Dispatchable;

    public function __construct(
        public AssistantVersion $releaseVersion,
    ) {
    }
}
