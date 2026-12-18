<?php

declare(strict_types=1);

namespace App\Services\Assistant\Repositories;

use App\Models\Assistants\AssistantReview;
use App\Services\Assistant\Values\AssistantReviewStatus;
use App\Services\System\Database\Eloquent\Repositories\AbstractRepository;
use App\Services\System\Database\Eloquent\Repositories\Attributes\UseModel;
use Illuminate\Database\DatabaseManager;

#[UseModel(AssistantReview::class)]
class AssistantReviewRepository extends AbstractRepository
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

    public function find(AssistantReview $review): AssistantReview
    {
        return $review->load(['assistant', 'assistantVersion']);
    }

    public function lockForUpdate(AssistantReview $review): ?AssistantReview
    {
        return $this->getQuery()->whereKey($review->getKey())->lockForUpdate()->first();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): AssistantReview
    {
        /** @var AssistantReview $review */
        $review = AssistantReview::unguarded(
            static fn (): AssistantReview => AssistantReview::query()->create($data),
        );

        return $review;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(AssistantReview $review, array $data): AssistantReview
    {
        $review->forceFill($data)->save();

        return $review;
    }

    public function openReviewFor(int $assistantId): ?AssistantReview
    {
        return $this->getQuery()
            ->where('assistant_id', $assistantId)
            ->whereIn('status', [
                AssistantReviewStatus::OPEN->value,
                AssistantReviewStatus::IN_PROGRESS->value,
            ])
            ->orderByDesc('id')
            ->first();
    }

    public function hasApprovedReviewForVersion(int $assistantId, int $approvedVersionId): bool
    {
        return $this->getQuery()
            ->where('assistant_id', $assistantId)
            ->where('assistant_version_id', $approvedVersionId)
            ->where('status', AssistantReviewStatus::APPROVED->value)
            ->exists();
    }
}
