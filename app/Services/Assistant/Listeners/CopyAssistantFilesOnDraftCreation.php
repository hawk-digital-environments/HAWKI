<?php

declare(strict_types=1);

namespace App\Services\Assistant\Listeners;

use App\Models\Assistants\AssistantAttachment;
use App\Models\User;
use App\Services\Assistant\Events\AssistantAttachmentStoredEvent;
use App\Services\Assistant\Events\AssistantDraftCreatedEvent;
use App\Services\Storage\FileStorageService;
use App\Services\Storage\Values\StoredFileCategory;
use App\Services\Storage\Values\StoredFileIdentifier;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Psr\Log\LoggerInterface;

class CopyAssistantFilesOnDraftCreation implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 300];

    public function __construct(
        private readonly FileStorageService $fileStorage,
        private readonly Dispatcher $events,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(AssistantDraftCreatedEvent $event): void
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
                $this->logger->error('Failed to copy assistant attachment file for draft creation.', [
                    'assistant_id' => $event->assistant->id,
                    'source_uuid' => $entry['sourceUuid'],
                    'target_uuid' => $targetAttachment->uuid,
                    'exception' => $e,
                ]);

                throw $e;
            }

            $uploader = User::query()->find($entry['userId']);
            if (null !== $uploader) {
                $this->events->dispatch(new AssistantAttachmentStoredEvent(
                    $event->assistant,
                    $targetAttachment,
                    $uploader,
                ));
            }
        }
    }
}
