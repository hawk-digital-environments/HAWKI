<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantSharedUser;
use App\Models\User;
use App\Policies\Traits\AuthorizesCreationAgainstRelatedTrait;
use App\Policies\Traits\AuthorizeViewAnyForUserTrait;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Every share is the creator's alone to see and change
 * ({@see AssistantPolicy::manageShares()}).
 */
class AssistantSharedUserPolicy
{
    use HandlesAuthorization;
    use AuthorizeViewAnyForUserTrait;
    use AuthorizesCreationAgainstRelatedTrait;

    public function view(User $user, AssistantSharedUser $share): bool
    {
        return $this->assistant()->manageShares($user, $share->assistant);
    }

    public function create(User $user): bool
    {
        return $this->authorizeCreationAgainstRelated('assistant', Assistant::class, 'manageShares');
    }

    public function update(User $user, AssistantSharedUser $share): bool
    {
        return $this->assistant()->manageShares($user, $share->assistant);
    }

    public function delete(User $user, AssistantSharedUser $share): bool
    {
        return $this->assistant()->manageShares($user, $share->assistant);
    }

    private function assistant(): AssistantPolicy
    {
        return app(AssistantPolicy::class);
    }
}
