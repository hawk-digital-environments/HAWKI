<?php

declare(strict_types=1);

namespace App\Services\Assistant\Events;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantVersion;
use Illuminate\Foundation\Events\Dispatchable;

readonly class AssistantReviewApprovedEvent
{
    use Dispatchable;

    public function __construct(
        public Assistant $assistant,
        public AssistantReview $review,
        public AssistantVersion $approvedVersion,
    ) {
    }
}
