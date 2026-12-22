<?php

declare(strict_types=1);

namespace App\Services\Assistant\Events;

use App\Models\Assistants\AssistantSubmissionBlock;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

readonly class AssistantSubmissionUnblockedEvent
{
    use Dispatchable;

    public function __construct(
        public AssistantSubmissionBlock $block,
        public User $admin,
    ) {
    }
}
