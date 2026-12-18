<?php

declare(strict_types=1);

namespace App\Services\AssistantKnowledge\Listeners;

use App\Services\Assistant\Events\AssistantReleasePipelineStartedEvent;
use App\Services\AssistantKnowledge\Jobs\MonitorAssistantReleaseIngestion;

/**
 * Starts the ingestion monitor for a release in preparation. It does not
 * queue ingestion itself: the copy listeners' AssistantAttachmentStoredEvent
 * dispatches and the monitor's own passes cover that.
 */
class IngestApprovedFiles
{
    public function handle(AssistantReleasePipelineStartedEvent $event): void
    {
        MonitorAssistantReleaseIngestion::dispatch($event->assistant->id, $event->approvedVersion->id);
    }
}
