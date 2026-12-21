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
readonly class AssistantReleaseOutcome
{
    private function __construct(
        public Assistant $assistant,
        public ?AssistantReview $review,
        public ?AssistantVersion $pendingRelease,
    ) {
    }

    public static function underReview(Assistant $assistant, AssistantReview $review): self
    {
        return new self($assistant, $review, null);
    }

    public static function preparing(Assistant $assistant, AssistantVersion $approvedRow): self
    {
        return new self($assistant, null, $approvedRow);
    }
}
