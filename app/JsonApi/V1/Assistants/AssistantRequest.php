<?php

declare(strict_types=1);

namespace App\JsonApi\V1\Assistants;

use App\Models\Assistants\Assistant;
use App\Services\Assistant\Values\AssistantFieldRules;
use LaravelJsonApi\Laravel\Http\Requests\ResourceRequest;

/**
 * The identity carries one writable attribute: `handle`, and only for its
 * single write from null to a value. Content lives on the draft row
 * ({@see \App\JsonApi\V1\AssistantVersions\AssistantVersionRequest}).
 */
class AssistantRequest extends ResourceRequest
{
    public function rules(): array
    {
        if (!$this->isUpdating()) {
            return [
                'handle' => $this->handleRules(),
            ];
        }

        return [
            'handle' => $this->model()?->handle === null
                ? ['sometimes', ...$this->handleRules()]
                : ['prohibited'],
        ];
    }

    /**
     * @return list<string>
     */
    private function handleRules(): array
    {
        return [
            'nullable',
            ...AssistantFieldRules::handle(),
            'unique:assistants,handle' . $this->uniqueIdSuffix(),
            'unique:ai_models,label',
        ];
    }

    /**
     * Excludes the current model from the handle uniqueness check on update so an
     * assistant can keep its own handle. Returns an empty string on create.
     */
    private function uniqueIdSuffix(): string
    {
        $id = $this->isUpdating() ? $this->model()?->getKey() : null;

        return null !== $id ? ',' . $id : '';
    }
}
