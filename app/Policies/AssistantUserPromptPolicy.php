<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Assistants\AssistantUserPrompt;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Policies\Traits\AuthorizesCreationAgainstRelatedTrait;
use App\Policies\Traits\AuthorizeViewAnyForUserTrait;
use Illuminate\Auth\Access\HandlesAuthorization;

class AssistantUserPromptPolicy
{
    use HandlesAuthorization;
    use AuthorizesCreationAgainstRelatedTrait;
    use AuthorizeViewAnyForUserTrait;

    public function view(User $user, AssistantUserPrompt $prompt): bool
    {
        return $this->versions()->view($user, $prompt->assistantVersion);
    }

    public function viewAssistantVersion(User $user, AssistantUserPrompt $prompt): bool
    {
        return $this->view($user, $prompt);
    }

    public function create(User $user): bool
    {
        return $this->authorizeCreationAgainstRelated('assistant_version', AssistantVersion::class, 'writeChildren');
    }

    public function update(User $user, AssistantUserPrompt $prompt): bool
    {
        return $this->versions()->writeChildren($user, $prompt->assistantVersion);
    }

    public function delete(User $user, AssistantUserPrompt $prompt): bool
    {
        return $this->update($user, $prompt);
    }

    private function versions(): AssistantVersionPolicy
    {
        return app(AssistantVersionPolicy::class);
    }
}
