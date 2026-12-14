<?php

declare(strict_types=1);

namespace App\Services\Assistant\Events;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use Illuminate\Foundation\Events\Dispatchable;

readonly class AssistantReviewSubmittedEvent
{
    use Dispatchable;

    public function __construct(
        public Assistant $assistant,
        public AssistantReview $review,
    ) {
    }
}
