<?php

declare(strict_types=1);

namespace App\Services\Assistant\Repositories;

use App\Models\Assistants\AssistantAttachment;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Storage\Values\AttachmentType;
use App\Services\Storage\Values\StoredFile;
use App\Services\Storage\Values\StoredFileIdentifier;
use App\Services\System\Database\Eloquent\Repositories\AbstractRepository;
use App\Services\System\Database\Eloquent\Repositories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;

#[UseModel(AssistantAttachment::class)]
class AssistantAttachmentRepository extends AbstractRepository
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function findOneByStoredFileIdentifier(StoredFileIdentifier $identifier): ?AssistantAttachment
    {
        return $this->findOneByUuid($identifier->uuid);
    }

    public function findOneByUuid(string $uuid): ?AssistantAttachment
    {
        return $this->getQuery()->where('uuid', $uuid)->first();
    }

    /** A knowledge file of one content row, by uuid. */
    public function findOnByUuid(AssistantVersion $row, string $uuid): AssistantAttachment
    {
        return $row->assistantAttachments()->where('uuid', $uuid)->firstOrFail();
    }

    /**
     * Every knowledge file without ingestion state, oldest first — except
     * those of rows in the release pipeline: their file copies may not have
     * landed yet, and a missing blob resolves as skipped. The ingestion
     * monitor owns them.
     *
     * @param callable(Collection<int, AssistantAttachment>): void $with
     */
    public function eachWithoutIngestionState(callable $with): void
    {
        $this->getQuery()
            ->whereNull('rag_status')
            ->whereHas('assistantVersion', static fn ($query) => $query->where('release_state', '!=', AssistantReleaseState::APPROVED->value))
            ->with('assistantVersion')
            ->chunkById(200, $with);
    }

    public function findOneByRagDocumentId(string $ragDocumentId): ?AssistantAttachment
    {
        return $this->getQuery()
            ->where('rag_document_id', $ragDocumentId)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return Collection<int, AssistantAttachment>
     */
    public function forVersionRow(AssistantVersion $row): Collection
    {
        return $row->assistantAttachments()->get();
    }

    public function assignToDraft(
        AssistantVersion $draft,
        StoredFile $file,
        User $user,
    ): ?AssistantAttachment {
        try {
            return $draft->assistantAttachments()->create([
                'uuid' => $file->getUuid(),
                'name' => $file->getOriginalFilename(),
                'mime' => $file->getMimeType(),
                'type' => AttachmentType::fromFileType($file->getFileType())->value,
                'user_id' => $user->id,
            ]);
        } catch (\Exception $e) {
            $this->logger->error(
                'Failed to assign attachment to assistant draft',
                [
                    'exception' => $e,
                    'assistant_version_id' => $draft->id,
                    'attachment_data' => [
                        'UUID' => $file->getUuid(),
                        'category' => $file->getCategory()->value,
                    ],
                ],
            );

            return null;
        }
    }
}
