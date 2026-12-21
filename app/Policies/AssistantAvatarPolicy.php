<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Assistants\AssistantAvatar;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Policies\Traits\AuthorizesCreationAgainstRelatedTrait;
use App\Policies\Traits\AuthorizeViewAnyForUserTrait;
use Illuminate\Auth\Access\HandlesAuthorization;

class AssistantAvatarPolicy
{
    use HandlesAuthorization;
    use AuthorizesCreationAgainstRelatedTrait;
    use AuthorizeViewAnyForUserTrait;

    public function view(User $user, AssistantAvatar $avatar): bool
    {
        return $this->versions()->view($user, $avatar->assistantVersion);
    }

    public function viewAssistantVersion(User $user, AssistantAvatar $avatar): bool
    {
        return $this->view($user, $avatar);
    }

    public function create(User $user): bool
    {
        return $this->authorizeCreationAgainstRelated('assistant_version', AssistantVersion::class, 'writeChildren');
    }

    public function update(User $user, AssistantAvatar $avatar): bool
    {
        return $this->versions()->writeChildren($user, $avatar->assistantVersion);
    }

    public function delete(User $user, AssistantAvatar $avatar): bool
    {
        return $this->update($user, $avatar);
    }

    private function versions(): AssistantVersionPolicy
    {
        return app(AssistantVersionPolicy::class);
    }
}
