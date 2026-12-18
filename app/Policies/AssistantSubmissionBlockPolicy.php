<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Assistants\AssistantSubmissionBlock;
use App\Models\User;
use App\Services\Assistant\Repositories\AssistantOrganizationRepository;
use App\Services\Organizations\OrgMembership;
use Illuminate\Auth\Access\HandlesAuthorization;

class AssistantSubmissionBlockPolicy
{
    use HandlesAuthorization;

    public function __construct(
        private readonly OrgMembership $orgMembership,
        private readonly AssistantOrganizationRepository $organizations,
    ) {
    }

    /**
     * The index is policy-scoped: org admins see their organizations' blocks,
     * everyone else exactly their own row.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, AssistantSubmissionBlock $block): bool
    {
        return $block->user_id === $user->id || $this->administers($user, $block->user);
    }

    /**
     * Each user lives in exactly one organization: the org admin of that
     * organization sets and lifts the block.
     */
    public function block(User $user, User $target): bool
    {
        return $this->administers($user, $target);
    }

    public function unblock(User $user, User $target): bool
    {
        return $this->administers($user, $target);
    }

    private function administers(User $admin, User $target): bool
    {
        $organization = $this->organizations->getForUser($target);

        return null !== $organization && $this->orgMembership->isAdminOf($admin, $organization);
    }
}
