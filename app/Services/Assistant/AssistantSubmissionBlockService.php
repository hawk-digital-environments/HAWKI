<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Models\Assistants\AssistantSubmissionBlock;
use App\Models\User;
use App\Services\Assistant\Events\AssistantSubmissionBlockedEvent;
use App\Services\Assistant\Events\AssistantSubmissionUnblockedEvent;
use App\Services\Assistant\Repositories\AssistantSubmissionBlockRepository;
use App\Services\System\Time\CarbonClockInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * @api
 */
#[Singleton]
readonly class AssistantSubmissionBlockService
{
    public function __construct(
        private AssistantSubmissionBlockRepository $repository,
        private CarbonClockInterface $clock,
        private Dispatcher $events,
    ) {
    }

    public function isBlocked(User $user): bool
    {
        return $this->repository->isBlocked($user);
    }

    public function block(User $user, User $admin, string $reason): AssistantSubmissionBlock
    {
        return $this->repository->transaction(function () use ($user, $admin, $reason): AssistantSubmissionBlock {
            $block = $this->repository->block($user, $admin, $reason);

            $this->repository->afterCommit(function () use ($block, $admin): void {
                $this->events->dispatch(new AssistantSubmissionBlockedEvent($block, $admin));
            });

            return $block;
        });
    }

    public function lift(User $user, User $admin): ?AssistantSubmissionBlock
    {
        return $this->repository->transaction(function () use ($user, $admin): ?AssistantSubmissionBlock {
            $block = $this->repository->lift($user, $this->clock->now());

            if (null !== $block) {
                $this->repository->afterCommit(function () use ($block, $admin): void {
                    $this->events->dispatch(new AssistantSubmissionUnblockedEvent($block, $admin));
                });
            }

            return $block;
        });
    }
}
