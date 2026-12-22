<?php

declare(strict_types=1);

namespace App\Policies;

use App\JsonApi\V1\AssistantVersions\AssistantVersionRequest;
use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Policies\Contracts\DefinesSensitiveIncludes;
use App\Policies\Traits\AuthorizesCreationAgainstRelatedTrait;
use App\Services\Assistant\Values\AssistantReleaseState;
use Illuminate\Auth\Access\HandlesAuthorization;

class AssistantVersionPolicy implements DefinesSensitiveIncludes
{
    use HandlesAuthorization;
    use AuthorizesCreationAgainstRelatedTrait;

    /**
     * Relationship include paths (schema field names) restricted to the
     * privileged tier — also when reached from the identity as
     * `release.<field>`.
     */
    public const PRIVILEGED_RELATIONSHIPS = [
        'assistant_attachments',
        'assistant_setting_values',
        'ai_tools',
        'reviews',
    ];

    public function __construct(
        private readonly AssistantPolicy $assistant,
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
     * Content rows are readable by the privileged tier only: a draft or a
     * release in preparation is never public content.
     */
    public function view(User $user, AssistantVersion $version): bool
    {
        return $this->updateDraft($user, $version);
    }

    /**
     * Creating a draft names the identity in the `assistant` relationship;
     * the identity's draft-edit tier decides.
     */
    public function create(User $user): bool
    {
        return $this->authorizeCreationAgainstRelated('assistant', Assistant::class, 'updateDraft');
    }

    /**
     * Authorization only decides who may write the row; which write a row
     * takes is the controller's record condition (422, the draft guard): a
     * release row takes a warning-only write by the author or an org admin,
     * every other write needs the draft-edit tier. The row's children are
     * gated by {@see writeChildren()}.
     */
    public function update(User $user, AssistantVersion $version): bool
    {
        if (AssistantReleaseState::RELEASE === $version->release_state && $this->writesOnlyWarning()) {
            return $this->setWarning($user, $version);
        }

        return $this->updateDraft($user, $version);
    }

    /**
     * Who may discard; whether the row is a draft is the controller's record
     * condition (422).
     */
    public function delete(User $user, AssistantVersion $version): bool
    {
        return $this->discardDraft($user, $version);
    }

    public function updateDraft(User $user, AssistantVersion $version): bool
    {
        return $this->assistant->updateDraft($user, $version->assistant);
    }

    /** May create, update or delete the children of the row (settings, prompts, avatar); which rows take them is the controllers' record condition. */
    public function writeChildren(User $user, AssistantVersion $version): bool
    {
        return $this->updateDraft($user, $version);
    }

    public function discardDraft(User $user, AssistantVersion $version): bool
    {
        return $this->updateDraft($user, $version);
    }

    public function setWarning(User $user, AssistantVersion $version): bool
    {
        return $user->id === $version->assistant->creator_id
            || $this->assistant->unpublish($user, $version->assistant);
    }

    // --- Relationships ---

    public function viewAssistant(User $user, AssistantVersion $version): bool
    {
        return $this->assistant->view($user, $version->assistant);
    }

    public function viewAssistantCategory(User $user, AssistantVersion $version): bool
    {
        return $this->view($user, $version);
    }

    public function viewAssistantAvatar(User $user, AssistantVersion $version): bool
    {
        return $this->view($user, $version);
    }

    public function viewAssistantUserPrompts(User $user, AssistantVersion $version): bool
    {
        return $this->view($user, $version);
    }

    public function viewAssistantTags(User $user, AssistantVersion $version): bool
    {
        return $this->view($user, $version);
    }

    public function viewAssistantSettingValues(User $user, AssistantVersion $version): bool
    {
        return $this->view($user, $version);
    }

    public function viewAssistantAttachments(User $user, AssistantVersion $version): bool
    {
        return $this->view($user, $version);
    }

    public function viewAiTools(User $user, AssistantVersion $version): bool
    {
        return $this->view($user, $version);
    }

    public function viewReviews(User $user, AssistantVersion $version): bool
    {
        return $this->view($user, $version);
    }

    /**
     * Gates the `capabilities` attribute: the capability selection is
     * configuration, not part of the public profile. Same tier as
     * {@see viewAiTools()} — keep both in lockstep.
     */
    public function viewCapabilities(User $user, AssistantVersion $version): bool
    {
        return $this->view($user, $version);
    }

    public function updateAiTools(User $user, AssistantVersion $version): bool
    {
        return $this->updateDraft($user, $version);
    }

    public function attachAiTools(User $user, AssistantVersion $version): bool
    {
        return $this->updateDraft($user, $version);
    }

    public function detachAiTools(User $user, AssistantVersion $version): bool
    {
        return $this->updateDraft($user, $version);
    }

    public function updateAssistantTags(User $user, AssistantVersion $version): bool
    {
        return $this->updateDraft($user, $version);
    }

    public function attachAssistantTags(User $user, AssistantVersion $version): bool
    {
        return $this->updateDraft($user, $version);
    }

    public function detachAssistantTags(User $user, AssistantVersion $version): bool
    {
        return $this->updateDraft($user, $version);
    }

    private function writesOnlyWarning(): bool
    {
        $attributes = array_keys((array) request()->input('data.attributes', []));
        $relationships = array_keys((array) request()->input('data.relationships', []));

        return [] !== $attributes
            && AssistantVersionRequest::writeAllowedOn(AssistantReleaseState::RELEASE, $attributes, $relationships);
    }
}
