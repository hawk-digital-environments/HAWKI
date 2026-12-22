<?php

declare(strict_types=1);

namespace App\Services\Assistant\Listeners;

use App\Services\Assistant\AssistantAttachmentFileCopier;
use App\Services\Assistant\Events\AssistantDraftCreatedEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Copies the knowledge files of a freshly created draft after the cloning
 * transaction committed.
 */
class CopyAssistantFilesOnDraftCreation implements ShouldQueue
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

    public function handle(AssistantDraftCreatedEvent $event): void
    {
        $this->copier->copyAll($event->assistant, $event->draft, $event->attachmentCopies);
    }
}
