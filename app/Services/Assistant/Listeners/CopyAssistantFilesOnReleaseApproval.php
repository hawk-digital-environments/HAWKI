<?php

declare(strict_types=1);

namespace App\Services\Assistant\Listeners;

use App\Models\Assistants\AssistantAttachment;
use App\Models\User;
use App\Services\Assistant\Events\AssistantAttachmentStoredEvent;
use App\Services\Assistant\Events\AssistantReleasePipelineStartedEvent;
use App\Services\Storage\FileStorageService;
use App\Services\Storage\Values\StoredFileCategory;
use App\Services\Storage\Values\StoredFileIdentifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Psr\Log\LoggerInterface;

/**
 * Copies the approved row's cloned attachment files after the pipeline
 * transaction commits. The release gets copies; the draft keeps its
 * originals. Each copy dispatches AssistantAttachmentStoredEvent so the
 * existing ingestion listener ingests into the approved row's dataset.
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
        private readonly FileStorageService $fileStorage,
        private readonly Dispatcher $events,
        private readonly LoggerInterface $logger,
    ) {
        // File work never runs inside the transaction that cloned the rows.
        $this->afterCommit = true;
    }

    public function handle(AssistantReleasePipelineStartedEvent $event): void
    {
        foreach ($event->attachmentCopyMap as $entry) {
            $targetAttachment = AssistantAttachment::query()->find($entry['targetAttachmentId']);
            if (null === $targetAttachment) {
                continue;
            }

            $sourceId = StoredFileIdentifier::fromString(
                StoredFileCategory::ASSISTANT->value . '-' . $entry['sourceUuid'],
            );

            try {
                $this->fileStorage->copy($sourceId, $targetAttachment->uuid);
            } catch (\Throwable $e) {
                $this->logger->error('Failed to copy assistant attachment file for release approval.', [
                    'assistant_id' => $event->assistant->id,
                    'assistant_version_id' => $event->approvedVersion->id,
                    'source_uuid' => $entry['sourceUuid'],
                    'target_uuid' => $targetAttachment->uuid,
                    'exception' => $e,
                ]);

                throw $e;
            }

            $this->events->dispatch(new AssistantAttachmentStoredEvent(
                $event->assistant,
                $targetAttachment,
                User::query()->find($entry['userId']),
            ));
        }
    }
}
