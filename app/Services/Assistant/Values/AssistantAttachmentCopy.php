<?php

declare(strict_types=1);

namespace App\Services\Assistant\Values;

use App\Models\Assistants\AssistantAttachment;
use App\Services\Storage\Values\StoredFileCategory;
use App\Services\Storage\Values\StoredFileIdentifier;

/**
 * One knowledge file cloned from a content row onto another: the source
 * row's stored file is copied under the clone's fresh uuid once the cloning
 * transaction has committed.
 */
readonly class AssistantAttachmentCopy
{
    public function __construct(
        public string $sourceUuid,
        public int $targetAttachmentId,
        /** The uploader of the source file, who owns the copy too. */
        public int $userId,
    ) {
    }

    public static function between(AssistantAttachment $source, AssistantAttachment $target): self
    {
        return new self($source->uuid, $target->id, $source->user_id);
    }

    /** The stored file to copy. */
    public function sourceIdentifier(): StoredFileIdentifier
    {
        return StoredFileIdentifier::fromCategoryAndUuid(StoredFileCategory::ASSISTANT, $this->sourceUuid);
    }
}
