<?php

declare(strict_types=1);

namespace App\Services\Assistant\Events;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantVersion;
use Illuminate\Foundation\Events\Dispatchable;

readonly class AssistantReleasePipelineStartedEvent
{
    use Dispatchable;

    /**
     * @param list<array{sourceUuid: string, targetAttachmentId: int, filename: string, userId: int}> $attachmentCopyMap
     */
    public function __construct(
        public Assistant $assistant,
        public AssistantVersion $approvedVersion,
        public array $attachmentCopyMap = [],
    ) {
    }
}
