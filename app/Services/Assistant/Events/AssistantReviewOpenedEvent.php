<?php

declare(strict_types=1);

namespace App\Services\Assistant\Events;

use App\Models\Assistants\AssistantReview;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

readonly class AssistantReviewOpenedEvent
{
    use Dispatchable;

    public function __construct(
        public AssistantReview $review,
        public User $reviewer,
    ) {
    }
}
