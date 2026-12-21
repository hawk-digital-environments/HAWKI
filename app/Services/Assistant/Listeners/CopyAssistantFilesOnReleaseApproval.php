<?php

declare(strict_types=1);

namespace App\Services\Assistant\Listeners;

use App\Services\Assistant\AssistantAttachmentFileCopier;
use App\Services\Assistant\Events\AssistantReleasePipelineStartedEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Copies the approved row's cloned knowledge files after the pipeline
 * transaction committed. The release gets copies; the draft keeps its
 * originals.
 */
class CopyAssistantFilesOnReleaseApproval implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 300];

    public function __construct(
        private readonly AssistantAttachmentFileCopier $copier,
    ) {
        // File work never runs inside the transaction that cloned the rows.
        $this->afterCommit = true;
    }

    public function handle(AssistantReleasePipelineStartedEvent $event): void
    {
        $this->copier->copyAll($event->assistant, $event->approvedVersion, $event->attachmentCopies);
    }
}
