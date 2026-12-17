<?php

declare(strict_types=1);

namespace App\JsonApi\V1\Assistants;

use App\Services\Assistant\Values\AssistantFieldRules;
use LaravelJsonApi\Laravel\Http\Requests\ResourceRequest;

/**
 * The identity carries one writable attribute: `handle`. It is repeatable
 * while the assistant drafts and frozen from the first release on — a
 * release-pending or released write is turned away by the controller's
 * update guard, with its cause. Content lives on the draft row
 * ({@see \App\JsonApi\V1\AssistantVersions\AssistantVersionRequest}).
 */
class AssistantRequest extends ResourceRequest
{
    public function rules(): array
    {
        $rules = $this->handleRules();

        return [
            'handle' => $this->isUpdating() ? ['sometimes', ...$rules] : $rules,
        ];
    }

    /**
     * An emptied handle means "no handle" and is stored as `null`: an empty
     * string would fail the format rule and, stored, read as a taken value
     * to the unique index.
     */
    public function validationData()
    {
        $data = parent::validationData();

        if (\array_key_exists('handle', $data) && '' === $data['handle']) {
            $data['handle'] = null;
        }

        return $data;
    }

    /**
     * The attribute keys the request carries, whatever their value.
     *
     * @return list<string>
     */
    public function writtenAttributeKeys(): array
    {
        $attributes = $this->json('data.attributes');

        return \is_array($attributes) ? array_keys($attributes) : [];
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
