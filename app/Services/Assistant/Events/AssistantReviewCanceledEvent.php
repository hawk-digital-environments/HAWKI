<?php

declare(strict_types=1);

namespace App\Services\Assistant\Events;

use App\Models\Assistants\AssistantReview;
use Illuminate\Foundation\Events\Dispatchable;

readonly class AssistantReviewCanceledEvent
{
    use Dispatchable;

    public function __construct(
        public AssistantReview $review,
    ) {
    }
}
