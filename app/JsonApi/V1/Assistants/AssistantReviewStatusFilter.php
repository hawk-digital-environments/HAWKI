<?php

declare(strict_types=1);

namespace App\JsonApi\V1\Assistants;

use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Illuminate\Support\Facades\Auth;
use LaravelJsonApi\Eloquent\Contracts\Filter;

/**
 * Filters to the current user's own assistants by review status (comma-
 * separated). Creator-scoped on purpose: review states are organization
 * business, and the org-wide queue is the admin surface (assistant-reviews).
 */
class AssistantReviewStatusFilter implements Filter
{
    public static function make(): self
    {
        return new self();
    }

    public function key(): string
    {
        return 'review_status';
    }

    public function apply($query, $value)
    {
        $statuses = [];
        foreach (array_map('trim', explode(',', (string) $value)) as $status) {
            $parsed = AssistantReviewStatus::tryFrom($status);
            if (null !== $parsed) {
                $statuses[] = $parsed;
            }
        }

        if ([] === $statuses) {
            return $query;
        }

        $user = Auth::user();
        if (null === $user) {
            return $query;
        }

        return app(AssistantRepository::class)
            ->filterByReviewStatus($query, $statuses)
            ->where('assistants.creator_id', $user->id);
    }

    public function isSingular(): bool
    {
        return false;
    }
}
