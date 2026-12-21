<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Assistants\AssistantReview;
use App\Models\User;
use App\Policies\Traits\AuthorizeViewAnyForUserTrait;
use App\Services\Assistant\Values\AssistantReviewStatus;
use App\Services\Assistant\Values\AssistantReviewTransition;
use App\Services\Organizations\OrgMembership;
use Illuminate\Auth\Access\HandlesAuthorization;

class AssistantReviewPolicy
{
    use HandlesAuthorization;
    use AuthorizeViewAnyForUserTrait;

    public function __construct(private readonly OrgMembership $orgMembership)
    {
    }

    public function view(User $user, AssistantReview $review): bool
    {
        if ($review->assistant->creator_id === $user->id) {
            return true;
        }

        return $this->isReviewer($user, $review);
    }

    public function viewAssistant(User $user, AssistantReview $review): bool
    {
        return $this->view($user, $review);
    }

    public function viewAssistantVersion(User $user, AssistantReview $review): bool
    {
        return $this->view($user, $review);
    }

    /**
     * The only writable field is `message`, while the review runs.
     */
    public function update(User $user, AssistantReview $review): bool
    {
        return AssistantReviewStatus::IN_PROGRESS === $review->status
            && $this->isReviewer($user, $review);
    }

    /**
     * Decisions are transitions: reviewers (org admins) open, approve, deny
     * and abort; only the author cancels.
     */
    public function transition(User $user, AssistantReview $review, AssistantReviewTransition $transition): bool
    {
        return AssistantReviewTransition::CANCEL === $transition
            ? $review->assistant->creator_id === $user->id
            : $this->isReviewer($user, $review);
    }

    /**
     * May the user decide reviews at all — an admin of at least one
     * organization? `update` remains the per-review boundary.
     */
    public function updateAny(User $user): bool
    {
        return $this->orgMembership->isAdminAnywhere($user);
    }

    private function isReviewer(User $user, AssistantReview $review): bool
    {
        return $this->orgMembership->isAdminOf($user, $review->assistant->organization_id);
    }
}
