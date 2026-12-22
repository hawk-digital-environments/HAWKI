<?php

declare(strict_types=1);

namespace App\Services\Assistant\Values;

enum AssistantReviewStatus: string
{
    case OPEN = 'open';
    case IN_PROGRESS = 'in_progress';
    case APPROVED = 'approved';
    case DENIED = 'denied';
    case CANCELED = 'canceled';
}
