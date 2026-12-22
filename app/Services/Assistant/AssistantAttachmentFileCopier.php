<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantVersion;
use App\Services\Assistant\Events\AssistantAttachmentStoredEvent;
use App\Services\Assistant\Repositories\AssistantAttachmentRepository;
use App\Services\Assistant\Values\AssistantAttachmentCopy;
use App\Services\Storage\FileStorageService;
use App\Services\Users\Repositories\UserRepository;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * Copies the stored files of a cloned content row after the cloning
 * transaction has committed: every clone's uuid gets its own copy of the
 * source file, and each copy dispatches AssistantAttachmentStoredEvent so
 * the existing ingestion listener indexes it into the target row's dataset.
 */
#[Singleton]
readonly class AssistantAttachmentFileCopier
{
    public function __construct(
        private FileStorageService $fileStorage,
        private AssistantAttachmentRepository $attachments,
        private UserRepository $users,
        private EventDispatcher $events,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<AssistantAttachmentCopy> $copies
     */
    public function copyAll(Assistant $assistant, AssistantVersion $row, array $copies): void
    {
        foreach ($copies as $copy) {
            $target = $this->attachments->findOne($copy->targetAttachmentId);

            if (null === $target) {
                continue;
            }

            try {
                $this->fileStorage->copy($copy->sourceIdentifier(), $target->uuid);
            } catch (\Throwable $e) {
                $this->logger->error('Failed to copy a cloned assistant attachment file.', [
                    'assistant_id' => $assistant->id,
                    'assistant_version_id' => $row->id,
                    'source_uuid' => $copy->sourceUuid,
                    'target_uuid' => $target->uuid,
                    'exception' => $e,
                ]);

                throw $e;
            }

            $this->events->dispatch(new AssistantAttachmentStoredEvent(
                $assistant,
                $target,
                $this->users->findOne($copy->userId),
            ));
        }
    }
}
