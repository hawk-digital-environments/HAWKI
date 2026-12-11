<?php

declare(strict_types=1);

namespace App\Services\Assistant\Values;

/**
 * The two lists an assistant's `assistant_shared_users` rows form: the
 * viewers (use only, once the shared stage is approved) and
 * the co-creators (edit at any stage). The pivot's `can_edit` flag tells them apart.
 */
enum AssistantShareRole: string
{
    case VIEWER = 'viewer';
    case CO_CREATOR = 'co_creator';

    public function canEdit(): bool
    {
        return self::CO_CREATOR === $this;
    }
}
