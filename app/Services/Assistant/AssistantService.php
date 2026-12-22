<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\User;
use App\Services\Assistant\Config\AssistantConfig;
use App\Services\Assistant\Events\AssistantAttachmentStoredEvent;
use App\Services\Assistant\Events\AssistantCreatedEvent;
use App\Services\Assistant\Events\AssistantReleaseStageChangedEvent;
use App\Services\Assistant\Events\AssistantReviewSubmittedEvent;
use App\Services\Assistant\Exceptions\AssistantDraftMissingException;
use App\Services\Assistant\Exceptions\AssistantReleaseDemotionException;
use App\Services\Assistant\Exceptions\AssistantReleaseNotInPreparationException;
use App\Services\Assistant\Exceptions\AssistantReleaseReviewGatedException;
use App\Services\Assistant\Exceptions\AssistantReleaseRowMissingException;
use App\Services\Assistant\Exceptions\AssistantSubmissionBlockedException;
use App\Services\Assistant\Exceptions\InvalidShareLinkException;
use App\Services\Assistant\Exceptions\OrganizationNotFoundException;
use App\Services\Assistant\Repositories\AssistantAttachmentRepository;
use App\Services\Assistant\Repositories\AssistantDraftRepository;
use App\Services\Assistant\Repositories\AssistantOrganizationRepository;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Repositories\AssistantReviewRepository;
use App\Services\Assistant\Repositories\AssistantSubmissionBlockRepository;
use App\Services\Assistant\Values\AssistantReleaseResult;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReviewStatus;
use App\Services\Assistant\Values\AssistantShare;
use App\Services\Assistant\Values\AssistantShareGrant;
use App\Services\Assistant\Values\AssistantShareLinkToken;
use App\Services\Storage\FileStorageService;
use App\Services\Storage\Values\FileReference;
use App\Services\Storage\Values\StoredFileCategory;
use App\Services\System\Time\CarbonClockInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;

/**
 * @api
 */
#[Singleton]
readonly class AssistantService
{
    public function __construct(
        private AssistantRepository $repository,
        private AssistantDraftService $draftService,
        private AssistantDraftRepository $draftRepository,
        private AssistantOrganizationRepository $organizationRepository,
        private AssistantReviewRepository $reviewRepository,
        private AssistantReleasePipeline $pipeline,
        private AssistantSubmissionBlockRepository $blockRepository,
        private EventDispatcher $events,
        private FileStorageService $fileStorage,
        private AssistantAttachmentRepository $assistantAttachmentRepository,
        private AssistantConfig $config,
        private CarbonClockInterface $clock,
    ) {
    }

    public function remix(Assistant $source, User $creator, ?int $organizationId = null): Assistant
    {
        return $this->draftRepository->transaction(function () use ($source, $creator, $organizationId): Assistant {
            $resolvedOrgId = null !== $organizationId
                ? ($this->organizationRepository->getForUserById($creator, $organizationId)->id
                    ?? throw OrganizationNotFoundException::forUserAndId($creator, $organizationId))
                : $this->organizationRepository->getForUser($creator)?->id;

            $sourceRelease = $this->repository->releaseRow($source->id);
            $clone = $this->repository->clone($source, $creator->id, $resolvedOrgId);
            $cloneDraft = $this->repository->draftRow($clone->id);

            if (null !== $sourceRelease && null !== $cloneDraft) {
                $this->draftRepository->cloneChildren($sourceRelease, $cloneDraft, includeAttachments: false, includeTools: false);

                // Tools and capabilities travel with the remix only when the
                // remixing user shares an organization with the source creator.
                $sourceCreator = $source->creator;
                if (null !== $sourceCreator && $this->organizationRepository->usersShareOrganization($creator, $sourceCreator)) {
                    $this->repository->syncTools($cloneDraft, $sourceRelease->ai_tools->pluck('id')->all());
                    $this->repository->copyCapabilities($cloneDraft, $sourceRelease);
                }
            }

            $clone->load('draft');

            // Knowledge files are NOT remixed: each assistant owns its own
            // files (and its own RAG dataset), so the clone starts empty.
            $this->draftRepository->afterCommit(function () use ($clone): void {
                $this->events->dispatch(new AssistantCreatedEvent($clone));
            });

            return $clone;
        });
    }

    public function setFavorite(Assistant $assistant, User $user, bool $isFavorite): void
    {
        $this->repository->setFavorite($assistant, $user, $isFavorite);
    }

    /**
     * @return list<AssistantShare>
     */
    public function listShares(Assistant $assistant): array
    {
        return $this->repository->listShares($assistant);
    }

    /**
     * @param list<AssistantShareGrant> $shares
     * @return list<AssistantShare>
     */
    public function syncShares(Assistant $assistant, array $shares): array
    {
        return $this->repository->syncShares($assistant, $shares);
    }

    /**
     * Mints a new multi-use share link that expires after the configured TTL.
     */
    public function createShareLink(Assistant $assistant, User $creator, bool $canEdit): AssistantShareLinkToken
    {
        $expiresAt = $this->clock->now()->addHours($this->config->shareLinkTtlHours);
        $token = $this->repository->createShareLink($assistant, $creator, $canEdit, $expiresAt);

        return AssistantShareLinkToken::mint($token, $canEdit, $expiresAt);
    }

    /**
     * Adds the user to the share list of the link's assistant with the link's grant.
     *
     * @throws InvalidShareLinkException when the token is unknown or expired
     */
    public function redeemShareLink(User $user, string $token): Assistant
    {
        $link = $this->repository->findRedeemableShareLink($token);
        if (null === $link || null === $link->assistant) {
            throw InvalidShareLinkException::make();
        }

        $this->repository->grantShare($link->assistant, $user->id, $link->can_edit);

        return $link->assistant;
    }

    /**
     * Revokes every outstanding share link of the assistant; minting stays
     * untouched and may issue a fresh link afterwards.
     */
    public function invalidateShareLink(Assistant $assistant): void
    {
        $this->repository->invalidateShareLinks($assistant);
    }

    public function release(Assistant $assistant, AssistantReleaseStage $target, ?string $note = null, ?User $actor = null): AssistantReleaseResult
    {
        return $this->draftRepository->transaction(function () use ($assistant, $target, $note, $actor): AssistantReleaseResult {
            $locked = $this->repository->lockForUpdate($assistant) ?? $assistant;

            $subjectUser = $actor ?? $locked->creator;
            if (null !== $subjectUser) {
                $block = $this->blockRepository->findActiveForUser($subjectUser);
                if (null !== $block) {
                    throw AssistantSubmissionBlockedException::forReason($block->reason);
                }
            }

            $this->draftService->assertDraftUnlocked($locked->id);

            $draft = $this->repository->draftRow($locked->id);
            if (null === $draft) {
                throw AssistantDraftMissingException::forAssistant($locked->id);
            }

            // Unpublish (org admin) is the only demotion: a private target never replaces a public release.
            $live = $this->repository->releaseRow($locked->id);
            if (AssistantReleaseStage::PRIVATE === $target && null !== $live && $live->release_stage->isPublic()) {
                throw AssistantReleaseDemotionException::forAssistant($locked->id);
            }

            $draft->release_note = $note;
            $draft->save();

            if ($target->isPublic()) {
                $review = $this->reviewRepository->create([
                    'assistant_id' => $locked->id,
                    'assistant_version_id' => $draft->id,
                    'status' => AssistantReviewStatus::OPEN,
                    'requested_release_stage' => $target,
                    'submitted_at' => $this->clock->now(),
                ]);

                $this->draftRepository->afterCommit(function () use ($locked, $review): void {
                    $this->events->dispatch(new AssistantReviewSubmittedEvent($locked, $review));
                });

                return AssistantReleaseResult::underReview($locked, $review);
            }

            // Private target skips review and enters the same async release pipeline.
            $approved = $this->pipeline->start($locked, $draft, AssistantReleaseStage::PRIVATE);

            return AssistantReleaseResult::preparing($locked, $approved);
        });
    }

    /**
     * Org-admin demotion: lowers the live release row's stage to private
     * without touching content, draft, or review rows.
     */
    public function unpublish(Assistant $assistant, ?string $note = null): void
    {
        $this->draftRepository->transaction(function () use ($assistant, $note): void {
            $locked = $this->repository->lockForUpdate($assistant) ?? $assistant;
            $release = $this->repository->releaseRow($locked->id);
            if (null === $release) {
                throw AssistantReleaseRowMissingException::forAssistant($locked->id);
            }

            $oldStage = $release->release_stage;
            if ($this->repository->setReleaseStage($release, AssistantReleaseStage::PRIVATE)) {
                $this->draftRepository->afterCommit(function () use ($locked, $oldStage, $note): void {
                    $this->events->dispatch(new AssistantReleaseStageChangedEvent($locked, $oldStage, AssistantReleaseStage::PRIVATE, $note));
                });
            }
        });
    }

    /**
     * Private-path abort: deletes the approved row and unlocks the draft.
     * Deflects when an approved review gates the release (reviewer's abort
     * transition owns the public path).
     */
    public function abortRelease(Assistant $assistant, ?User $actor = null): void
    {
        $this->draftRepository->transaction(function () use ($assistant, $actor): void {
            $locked = $this->repository->lockForUpdate($assistant) ?? $assistant;
            $approved = $this->repository->approvedRow($locked->id);
            if (null === $approved) {
                throw AssistantReleaseNotInPreparationException::forAssistant($locked->id);
            }

            if ($this->reviewRepository->hasApprovedReviewForVersion($locked->id, $approved->id)) {
                throw AssistantReleaseReviewGatedException::forAssistant($locked->id);
            }

            $this->pipeline->abort($approved, $actor);
        });
    }

    /**
     * Deletes one knowledge file of the identity's draft row (the only
     * editable surface) — guarded by the derived draft lock.
     */
    public function deleteAttachment(Assistant $assistant, string $uuid): void
    {
        $this->draftService->assertDraftUnlocked($assistant->id);

        $draft = $this->repository->draftRow($assistant->id);
        if (null === $draft) {
            throw AssistantDraftMissingException::forAssistant($assistant->id);
        }

        $this->assistantAttachmentRepository->findOnByUuid($draft, $uuid)->delete();
    }

    /**
     * Handle upload of an attachment for an assistant's draft row.
     */
    public function uploadAttachment(FileReference $file, Assistant $assistant, User $user): void
    {
        $this->draftService->assertDraftUnlocked($assistant->id);

        $draft = $this->repository->draftRow($assistant->id);
        if (null === $draft) {
            throw AssistantDraftMissingException::forAssistant($assistant->id);
        }

        $storedFile = $this->fileStorage->store(
            file: $file,
            category: StoredFileCategory::ASSISTANT,
        );
        $assistantAttachment = $this->assistantAttachmentRepository->assignToDraft(
            draft: $draft,
            file: $storedFile,
            user: $user,
        );

        if (null !== $assistantAttachment) {
            $this->events->dispatch(new AssistantAttachmentStoredEvent($assistant, $assistantAttachment, $user));
        }
    }
}
