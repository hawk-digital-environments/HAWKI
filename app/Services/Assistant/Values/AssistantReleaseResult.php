<?php

declare(strict_types=1);

namespace App\Services\Assistant\Values;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantVersion;

/**
 * What a release request started: a review for a public target, the release
 * pipeline for a private one.
 */
readonly class AssistantReleaseResult
{
    private function __construct(
        public Assistant $assistant,
        private AssistantReview|AssistantVersion $startedRow,
    ) {
    }

    public static function underReview(Assistant $assistant, AssistantReview $review): self
    {
        return new self($assistant, $review);
    }

    public static function preparing(Assistant $assistant, AssistantVersion $approvedRow): self
    {
        return new self($assistant, $approvedRow);
    }

    /**
     * The action's `meta`: the row the request started, as a resource
     * identifier keyed by the relationship it now occupies.
     *
     * @return array{review: array{type: 'assistant-reviews', id: string}}|array{pending_release: array{type: 'assistant-versions', id: string}}
     */
    public function toArray(): array
    {
        $row = $this->startedRow;

        return $row instanceof AssistantReview
            ? ['review' => ['type' => 'assistant-reviews', 'id' => (string) $row->id]]
            : ['pending_release' => ['type' => 'assistant-versions', 'id' => (string) $row->id]];
    }
}
