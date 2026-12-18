<?php

declare(strict_types=1);

namespace App\Services\Assistant\StateMachines;

use App\Services\Assistant\Exceptions\AssistantReviewIllegalTransitionException;
use App\Services\Assistant\Values\AssistantReviewStatus;
use App\Services\System\StateMachines\StateMachineDefinition;
use Illuminate\Container\Attributes\Singleton;

#[Singleton]
final class AssistantReviewStateMachine
{
    private ?StateMachineDefinition $definition = null;

    public function definition(): StateMachineDefinition
    {
        return $this->definition ??= (new StateMachineDefinition('status'))
            ->state(AssistantReviewStatus::OPEN)
            ->state(AssistantReviewStatus::IN_PROGRESS)
            ->state(AssistantReviewStatus::APPROVED)
            ->state(AssistantReviewStatus::DENIED)
            ->state(AssistantReviewStatus::CANCELED)
            ->default(AssistantReviewStatus::OPEN)
            ->transition('open', AssistantReviewStatus::OPEN, AssistantReviewStatus::IN_PROGRESS)
            ->transition('approve', AssistantReviewStatus::IN_PROGRESS, AssistantReviewStatus::APPROVED)
            ->transition('deny', AssistantReviewStatus::IN_PROGRESS, AssistantReviewStatus::DENIED)
            ->transition('cancel', AssistantReviewStatus::OPEN, AssistantReviewStatus::CANCELED)
            ->transition('abort', AssistantReviewStatus::APPROVED, AssistantReviewStatus::IN_PROGRESS)
            ->throwsOnIllegal(AssistantReviewIllegalTransitionException::class);
    }
}
