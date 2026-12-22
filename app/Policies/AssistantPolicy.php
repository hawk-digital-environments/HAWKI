<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Assistants\Assistant;
use App\Models\User;
use App\Policies\Contracts\DefinesSensitiveIncludes;
use App\Policies\Traits\AuthorizeCreateForUserTrait;
use App\Policies\Traits\AuthorizeViewAnyForUserTrait;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Repositories\AssistantSubmissionBlockRepository;
use App\Services\Organizations\OrgMembership;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class AssistantPolicy implements DefinesSensitiveIncludes
{
    use HandlesAuthorization;
    use AuthorizeCreateForUserTrait { create as createForAnyUser; }
    use AuthorizeViewAnyForUserTrait;

    /**
     * Relationship include paths (schema field names) restricted to the
     * privileged tier (creator, edit-granted sharee, org admin): unreleased
     * content and the submission history are never public.
     */
    public const PRIVILEGED_RELATIONSHIPS = [
        'draft',
        'pending_release',
        'reviews',
        'assistant_feedback',
    ];

    /**
     * The identity's content-row relationships, by include-path segment →
     * model relation method.
     */
    public const CONTENT_ROW_RELATIONS = [
        'draft' => 'draft',
        'release' => 'release',
        'pending_release' => 'pendingRelease',
    ];

    public function __construct(
        private readonly OrgMembership $orgMembership,
        private readonly AssistantRepository $repository,
        private readonly AssistantSubmissionBlockRepository $blockRepository,
    ) {
    }

    /**
     * @return list<string>
     */
    public function sensitiveIncludes(): array
    {
        return self::PRIVILEGED_RELATIONSHIPS;
    }

    /**
     * Whether an include path touches a segment only the privileged tier may
     * read — at the identity root, or one level below a content row
     * (`release.assistant_attachments`).
     */
    public static function includeNeedsPrivilegedTier(string $path): bool
    {
        $segments = explode('.', $path);
        $root = $segments[0];

        if (\in_array($root, self::PRIVILEGED_RELATIONSHIPS, true)) {
            return true;
        }

        return isset(self::CONTENT_ROW_RELATIONS[$root])
            && isset($segments[1])
            && \in_array($segments[1], AssistantVersionPolicy::PRIVILEGED_RELATIONSHIPS, true);
    }

    public function view(User $user, Assistant $assistant): bool
    {
        return $this->isVisibleTo($assistant, $user);
    }

    /**
     * The identity PATCH carries the handle write only: the creator or an
     * edit-granted sharee, the tier that may edit content today.
     */
    public function update(User $user, Assistant $assistant): bool
    {
        return $user->id === $assistant->creator_id
            || $this->repository->canEditViaShare($user, $assistant);
    }

    /**
     * Editing the draft content (rows and children): the privileged tier.
     */
    public function updateDraft(User $user, Assistant $assistant): bool
    {
        return $this->isPrivileged($user, $assistant);
    }

    /**
     * Any signed-in user may create assistants — unless an org admin
     * blocked them from doing so (403 with the stored reason).
     */
    public function create(?User $user): Response
    {
        $verdict = $this->createForAnyUser($user);

        // Policies deny, they never throw: action links evaluate abilities on
        // every document a blocked user receives.
        return $verdict->allowed() ? ($this->blockVerdict($user) ?? $verdict) : $verdict;
    }

    public function delete(User $user, Assistant $assistant): bool
    {
        return $user->id === $assistant->creator_id;
    }

    public function remix(User $user, Assistant $assistant): bool
    {
        // Remixing requires both an opt-in on the source's release row AND
        // visibility into it: otherwise any authenticated caller could clone
        // a draft/private assistant just by knowing its id.
        $release = $this->repository->releaseRow($assistant->id);

        return null !== $release
            && $release->allow_remix
            && $this->view($user, $assistant);
    }

    /**
     * Submitting a release sits with the creator — unless blocked (403 with
     * the stored reason).
     *
     * @return Response|bool
     */
    public function release(User $user, Assistant $assistant): Response|bool
    {
        if ($user->id !== $assistant->creator_id) {
            return false;
        }

        return $this->blockVerdict($user) ?? true;
    }

    /**
     * Unpublish is the only demotion of a live release — an org-admin tool.
     */
    public function unpublish(User $user, Assistant $assistant): bool
    {
        return $this->orgMembership->isAdminOf($user, $assistant->organization_id);
    }

    /**
     * Stopping a private release in preparation: the author or an org
     * admin. The service keeps it on the private path.
     */
    public function abortRelease(User $user, Assistant $assistant): bool
    {
        return $user->id === $assistant->creator_id
            || $this->orgMembership->isAdminOf($user, $assistant->organization_id);
    }

    public function addFavorite(User $user, Assistant $assistant): bool
    {
        return $this->view($user, $assistant);
    }

    public function removeFavorite(User $user, Assistant $assistant): bool
    {
        return $this->view($user, $assistant);
    }

    /**
     * Managing the share list is a creator-only concern: sharees use (or
     * edit) the assistant but never re-distribute it.
     */
    public function listShares(User $user, Assistant $assistant): bool
    {
        return $user->id === $assistant->creator_id;
    }

    public function syncShares(User $user, Assistant $assistant): bool
    {
        return $user->id === $assistant->creator_id;
    }

    /**
     * Share links grant the same access as the share list, so minting one
     * sits with the same creator-only tier.
     */
    public function createShareLink(User $user, Assistant $assistant): bool
    {
        return $this->syncShares($user, $assistant);
    }

    /**
     * Revoking sits with minting: creator-only, same tier as the share list.
     */
    public function invalidateShareLinks(User $user, Assistant $assistant): bool
    {
        return $this->syncShares($user, $assistant);
    }

    /**
     * Knowledge files live on the draft row, so uploads and deletions
     * follow the draft-edit tier.
     */
    public function uploadAttachment(User $user, Assistant $assistant): bool
    {
        return $this->updateDraft($user, $assistant);
    }

    public function deleteAttachment(User $user, Assistant $assistant): bool
    {
        return $this->updateDraft($user, $assistant);
    }

    // --- Relationship visibility ---

    public function viewDraft(User $user, Assistant $assistant): bool
    {
        return $this->isPrivileged($user, $assistant);
    }

    public function viewRelease(User $user, Assistant $assistant): bool
    {
        return $this->canViewAssistant($user, $assistant);
    }

    public function viewPendingRelease(User $user, Assistant $assistant): bool
    {
        return $this->isPrivileged($user, $assistant);
    }

    public function viewReviews(User $user, Assistant $assistant): bool
    {
        return $this->isPrivileged($user, $assistant);
    }

    public function viewAssistantCategory(User $user, Assistant $assistant): bool
    {
        return $this->canViewAssistant($user, $assistant);
    }

    public function viewAssistantFeedback(User $user, Assistant $assistant): bool
    {
        return $this->isPrivileged($user, $assistant);
    }

    public function viewCreator(User $user, Assistant $assistant): bool
    {
        return $this->canViewAssistant($user, $assistant);
    }

    public function viewRemixCreator(User $user, Assistant $assistant): bool
    {
        return $this->canViewAssistant($user, $assistant);
    }

    public function viewRemixedAssistant(User $user, Assistant $assistant): bool
    {
        return $this->canViewAssistant($user, $assistant);
    }

    public function viewOrganization(User $user, Assistant $assistant): bool
    {
        return $this->canViewAssistant($user, $assistant);
    }

    public function viewSharedUsers(User $user, Assistant $assistant): bool
    {
        return $user->id === $assistant->creator_id;
    }

    // --- Internal helpers ---

    private function canViewAssistant(User $user, Assistant $assistant): bool
    {
        return $this->view($user, $assistant);
    }

    private function isVisibleTo(Assistant $assistant, User $user): bool
    {
        return $this->repository->isVisibleTo($assistant, $user);
    }

    private function isPrivileged(User $user, Assistant $assistant): bool
    {
        return $this->repository->isPrivileged($user, $assistant);
    }

    /**
     * The denial for an actively blocked user, carrying the stored reason.
     */
    private function blockVerdict(User $user): ?Response
    {
        $block = $this->blockRepository->findActiveForUser($user);

        return null === $block ? null : $this->deny(\sprintf('User is blocked from assistant creation and release submission: %s', $block->reason));
    }
}
