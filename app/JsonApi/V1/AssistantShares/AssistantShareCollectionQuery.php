<?php

declare(strict_types=1);

namespace App\JsonApi\V1\AssistantShares;

use LaravelJsonApi\Laravel\Http\Requests\ResourceQuery;
use LaravelJsonApi\Validation\Rule as JsonApiRule;

class AssistantShareCollectionQuery extends ResourceQuery
{
    public function rules(): array
    {
        return [
            'fields' => [JsonApiRule::fieldSets()],
            'filter' => [JsonApiRule::filter()],
            'include' => [JsonApiRule::includePaths()],
            'page' => [JsonApiRule::notSupported()],
            'sort' => [JsonApiRule::sort()],
        ];
    }
}
