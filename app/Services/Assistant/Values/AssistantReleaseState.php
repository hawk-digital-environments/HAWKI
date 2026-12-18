<?php

declare(strict_types=1);

namespace App\Services\Assistant\Values;

enum AssistantReleaseState: string
{
    case DRAFT = 'draft';
    case APPROVED = 'approved';
    case RELEASE = 'release';
}
