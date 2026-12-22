<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Assistants\AssistantSettingValue;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Policies\Traits\AuthorizesCreationAgainstRelatedTrait;
use App\Policies\Traits\AuthorizeViewAnyForUserTrait;
use Illuminate\Auth\Access\HandlesAuthorization;

class AssistantSettingValuePolicy
{
    use HandlesAuthorization;
    use AuthorizesCreationAgainstRelatedTrait;
    use AuthorizeViewAnyForUserTrait;

    public function view(User $user, AssistantSettingValue $value): bool
    {
        return $this->versions()->view($user, $value->assistantVersion);
    }

    public function viewAssistantVersion(User $user, AssistantSettingValue $value): bool
    {
        return $this->view($user, $value);
    }

    public function create(User $user): bool
    {
        return $this->authorizeCreationAgainstRelated('assistant_version', AssistantVersion::class, 'writeChildren');
    }

    public function update(User $user, AssistantSettingValue $value): bool
    {
        return $this->versions()->writeChildren($user, $value->assistantVersion);
    }

    public function delete(User $user, AssistantSettingValue $value): bool
    {
        return $this->update($user, $value);
    }

    private function versions(): AssistantVersionPolicy
    {
        return app(AssistantVersionPolicy::class);
    }
}
