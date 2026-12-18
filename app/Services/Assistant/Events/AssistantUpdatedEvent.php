<?php

declare(strict_types=1);

namespace App\Services\Assistant\Events;

use App\Models\Assistants\AssistantVersion;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Fired after a content row was saved through the API — the draft's autosave,
 * its children (settings, prompts, avatar, files), or a release row's
 * `warning`. Carries the changed field keys.
 */
readonly class AssistantUpdatedEvent
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param array<int, string> $changedKeys
     */
    public function __construct(
        public AssistantVersion $version,
        public array $changedKeys = [],
    ) {
    }
}
