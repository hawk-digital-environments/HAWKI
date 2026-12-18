<?php

declare(strict_types=1);

namespace App\Services\Assistant\StateMachines;

use App\Services\Assistant\Exceptions\AssistantReleaseIllegalTransitionException;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\System\StateMachines\StateMachineDefinition;
use Illuminate\Container\Attributes\Singleton;

#[Singleton]
final class AssistantReleaseStateMachine
{
    private ?StateMachineDefinition $definition = null;

    public function definition(): StateMachineDefinition
    {
        return $this->definition ??= (new StateMachineDefinition('release_state'))
            ->state(AssistantReleaseState::DRAFT)
            ->state(AssistantReleaseState::APPROVED)
            ->state(AssistantReleaseState::RELEASE)
            ->default(AssistantReleaseState::DRAFT)
            ->transition('release', AssistantReleaseState::APPROVED, AssistantReleaseState::RELEASE)
            ->throwsOnIllegal(AssistantReleaseIllegalTransitionException::class);
    }
}
