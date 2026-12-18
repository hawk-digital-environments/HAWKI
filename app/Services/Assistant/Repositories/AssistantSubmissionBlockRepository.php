<?php

declare(strict_types=1);

namespace App\Services\Assistant\Repositories;

use App\Models\Assistants\AssistantSubmissionBlock;
use App\Models\User;
use App\Services\System\Database\Eloquent\Repositories\AbstractRepository;
use App\Services\System\Database\Eloquent\Repositories\Attributes\UseModel;
use Carbon\CarbonInterface;
use Illuminate\Database\DatabaseManager;

#[UseModel(AssistantSubmissionBlock::class)]
class AssistantSubmissionBlockRepository extends AbstractRepository
{
    public function __construct(
        private readonly DatabaseManager $db,
    ) {
    }

    /**
     * @template TReturn
     *
     * @param callable(): TReturn $callback
     *
     * @return TReturn
     */
    public function transaction(callable $callback): mixed
    {
        return $this->db->transaction($callback);
    }

    public function afterCommit(callable $callback): void
    {
        $this->db->afterCommit($callback);
    }

    public function isBlocked(User $user): bool
    {
        return $this->getQuery()
            ->where('user_id', $user->id)
            ->whereNull('lifted_at')
            ->exists();
    }

    public function findForUser(User $user): ?AssistantSubmissionBlock
    {
        return $this->getQuery()
            ->where('user_id', $user->id)
            ->first();
    }

    public function findActiveForUser(User $user): ?AssistantSubmissionBlock
    {
        return $this->getQuery()
            ->where('user_id', $user->id)
            ->whereNull('lifted_at')
            ->first();
    }

    public function block(User $user, User $admin, string $reason): AssistantSubmissionBlock
    {
        $block = $this->findForUser($user) ?? new AssistantSubmissionBlock();
        $block->forceFill([
            'user_id' => $user->id,
            'blocked_by_user_id' => $admin->id,
            'reason' => $reason,
            'lifted_at' => null,
        ])->save();

        return $block;
    }

    public function lift(User $user, CarbonInterface $now): ?AssistantSubmissionBlock
    {
        $block = $this->findActiveForUser($user);
        if (null === $block) {
            return null;
        }

        $block->forceFill(['lifted_at' => $now])->save();

        return $block;
    }
}
