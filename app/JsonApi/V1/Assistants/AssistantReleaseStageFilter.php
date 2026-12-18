<?php

declare(strict_types=1);

namespace App\JsonApi\V1\Assistants;

use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Values\AssistantReleaseStage;
use LaravelJsonApi\Eloquent\Filters\WhereIn;

/**
 * `filter[release_stage]=organizational,federated` — identities whose
 * release row sits in one of the given stages. The stage lives on the
 * content row, so the values resolve through it; as a WhereIn the filter
 * keeps its column metadata for the OpenAPI and client-schema builders.
 */
final class AssistantReleaseStageFilter extends WhereIn
{
    public static function make(string $name = 'release_stage', ?string $column = null): self
    {
        return (new static($name))->delimiter(',');
    }

    public function apply($query, $value)
    {
        $stages = [];

        foreach (array_map('trim', explode(',', (string) $value)) as $stage) {
            $parsed = AssistantReleaseStage::tryFrom($stage);

            if (null !== $parsed) {
                $stages[] = $parsed;
            }
        }

        if ([] === $stages) {
            return $query;
        }

        return app(AssistantRepository::class)->filterByReleaseStage($query, $stages);
    }
}
