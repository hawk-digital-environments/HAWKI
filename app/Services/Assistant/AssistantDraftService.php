<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantVersion;
use App\Services\Assistant\Events\AssistantDraftCreatedEvent;
use App\Services\Assistant\Events\AssistantDraftDiscardedEvent;
use App\Services\Assistant\Exceptions\AssistantDraftLockedException;
use App\Services\Assistant\Exceptions\AssistantDraftNotDiscardableException;
use App\Services\Assistant\Exceptions\AssistantReleaseRowMissingException;
use App\Services\Assistant\Exceptions\AssistantVersionNotEditableException;
use App\Services\Assistant\Repositories\AssistantDraftRepository;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * @api
 */
#[Singleton]
readonly class AssistantDraftService
{
    public function __construct(
        private AssistantRepository $assistantRepository,
        private AssistantDraftRepository $draftRepository,
        private Dispatcher $events,
    ) {
    }

    /**
     * The builder's "create draft" entry point: a fresh draft from the
     * release row when one exists, an empty draft otherwise (an assistant
     * that never released, or whose only draft was discarded).
     */
    public function createDraft(Assistant $identity): AssistantVersion
    {
        if (null === $this->assistantRepository->releaseRow($identity->id)) {
            return $this->createEmpty($identity);
        }

        return $this->createFromRelease($identity);
    }

    public function createEmpty(Assistant $identity): AssistantVersion
    {
        return $this->draftRepository->transaction(function () use ($identity): AssistantVersion {
            $locked = $this->assistantRepository->lockForUpdate($identity) ?? $identity;
            $this->assertDraftUnlocked($locked->id);

            $existing = $this->assistantRepository->draftRow($locked->id);
            if (null !== $existing) {
                $this->draftRepository->deleteCascade($existing);
            }

            $draft = $this->draftRepository->createEmpty($locked);

            $this->draftRepository->afterCommit(function () use ($locked, $draft): void {
                $this->events->dispatch(new AssistantDraftCreatedEvent($locked, $draft));
            });

            return $draft;
        });
    }

    public function createFromRelease(Assistant $identity): AssistantVersion
    {
        return $this->draftRepository->transaction(function () use ($identity): AssistantVersion {
            $locked = $this->assistantRepository->lockForUpdate($identity) ?? $identity;
            $this->assertDraftUnlocked($locked->id);

            $releaseRow = $this->assistantRepository->releaseRow($locked->id);
            if (null === $releaseRow) {
                throw AssistantReleaseRowMissingException::forAssistant($locked->id);
            }

            $existing = $this->assistantRepository->draftRow($locked->id);
            if (null !== $existing) {
                $this->draftRepository->deleteCascade($existing);
            }

            $draft = $this->draftRepository->cloneRow(
                $releaseRow,
                AssistantReleaseState::DRAFT,
                AssistantReleaseStage::DRAFT,
            );
            $attachmentCopies = $this->draftRepository->cloneChildren($releaseRow, $draft);

            $this->draftRepository->afterCommit(function () use ($locked, $draft, $attachmentCopies): void {
                $this->events->dispatch(new AssistantDraftCreatedEvent($locked, $draft, $attachmentCopies));
            });

            return $draft;
        });
    }

    public function discard(AssistantVersion $draft): void
    {
        if (AssistantReleaseState::DRAFT !== $draft->release_state) {
            throw AssistantDraftNotDiscardableException::forState($draft->release_state);
        }

        $this->draftRepository->transaction(function () use ($draft): void {
            $identity = $draft->assistant;
            $locked = $this->assistantRepository->lockForUpdate($identity) ?? $identity;
            $this->assertDraftUnlocked($locked->id);

            $discardedId = $draft->id;
            $this->draftRepository->deleteCascade($draft);

            $this->draftRepository->afterCommit(function () use ($locked, $discardedId): void {
                $this->events->dispatch(new AssistantDraftDiscardedEvent($locked, $discardedId));
            });
        });
    }

    /**
     * The guard every draft write path shares: throws with the lock's reason
     * while a review or a release in preparation sits on the identity.
     */
    public function assertDraftUnlocked(int $assistantId): void
    {
        $reason = $this->assistantRepository->draftLockReason($assistantId);
        if (null !== $reason) {
            throw AssistantDraftLockedException::forReason($reason);
        }
    }

    /**
     * The record condition of every write to a content row's children
     * (settings, prompts, avatar): the row is a draft, and it is unlocked.
     */
    public function assertChildrenWritable(AssistantVersion $row): void
    {
        if (AssistantReleaseState::DRAFT !== $row->release_state) {
            throw AssistantVersionNotEditableException::forVersion($row);
        }

        $this->assertDraftUnlocked($row->assistant_id);
    }

    /** {@see assertChildrenWritable()} for the row a create request names by id. */
    public function assertChildrenWritableOn(int $versionRowId): void
    {
        $row = $this->draftRepository->findVersion($versionRowId)
            ?? throw (new ModelNotFoundException())->setModel(AssistantVersion::class, [$versionRowId]);

        $this->assertChildrenWritable($row);
    }
}
