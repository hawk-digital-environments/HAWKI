<?php

declare(strict_types=1);

namespace App\JsonApi\V1\Assistants;

use App\Services\Assistant\Repositories\AssistantRepository;
use LaravelJsonApi\Eloquent\Contracts\Filter;
use LaravelJsonApi\Eloquent\Filters\Concerns\DeserializesValue;
use LaravelJsonApi\Eloquent\Filters\Concerns\IsSingular;

/**
 * `filter[is_draft_only]=true` — identities that own a draft row and no
 * release row: the author's not-yet-released assistants. `false` keeps the
 * rest (anything with a live release).
 */
final class AssistantDraftOnlyFilter implements Filter
{
    use DeserializesValue;
    use IsSingular;

    public static function make(): self
    {
        return new self();
    }

    public function key(): string
    {
        return 'is_draft_only';
    }

    public function apply($query, $value)
    {
        return app(AssistantRepository::class)->filterByDraftOnly($query, filter_var($value, \FILTER_VALIDATE_BOOLEAN));
    }
}
