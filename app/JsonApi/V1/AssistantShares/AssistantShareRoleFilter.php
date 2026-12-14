<?php

declare(strict_types=1);

namespace App\JsonApi\V1\AssistantShares;

use App\Services\Assistant\Values\AssistantShareRole;
use LaravelJsonApi\Eloquent\Contracts\Filter;
use LaravelJsonApi\Eloquent\Filters\Concerns\DeserializesValue;
use LaravelJsonApi\Eloquent\Filters\Concerns\IsSingular;

/**
 * `filter[role]=viewer|co_creator`, mapped onto the stored `can_edit` flag.
 */
class AssistantShareRoleFilter implements Filter
{
    use DeserializesValue;
    use IsSingular;

    public static function make(): self
    {
        return new self();
    }

    public function key(): string
    {
        return 'role';
    }

    public function apply($query, $value)
    {
        $role = AssistantShareRole::tryFrom((string) $this->deserialize($value));

        return null === $role
            ? $query->whereRaw('1 = 0')
            : $query->where('can_edit', $role->canEdit());
    }
}
