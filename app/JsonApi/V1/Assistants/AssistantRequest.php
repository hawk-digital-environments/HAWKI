<?php

declare(strict_types=1);

namespace App\JsonApi\V1\Assistants;

use App\Models\Ai\AiModel;
use App\Models\Assistants\Assistant;
use App\Services\Ai\Agents\Implementations\Chat\Values\ToolTransferData;
use App\Services\Ai\Models\Capabilities\AiModelCapabilityRegistry;
use App\Services\Ai\Models\Identifiers\ModelFinder;
use App\Services\Ai\Tools\CapabilityAvailability;
use App\Services\Assistant\Values\AssistantFieldRules;
use LaravelJsonApi\Laravel\Http\Requests\ResourceRequest;
use LaravelJsonApi\Validation\Rule as JsonApiRule;

class AssistantRequest extends ResourceRequest
{
    /**
     * Fields whose rules are identical between create and update except for the
     * "sometimes" presence modifier added on update.
     */
    private const UPDATE_NULLABLE_FIELDS = [
        'system_prompt',
        'greeting',
        'description',
        'detail_description',
        'capabilities',
    ];

    public function rules(
        AiModelCapabilityRegistry $capabilityRegistry,
        ModelFinder $modelFinder,
        CapabilityAvailability $capabilityAvailability,
    ): array {
        $rules = [
            'name' => AssistantFieldRules::name(),
            'handle' => [
                'nullable',
                ...AssistantFieldRules::handle(),
                'unique:assistants,handle' . $this->uniqueIdSuffix(),
                'unique:ai_models,label',
            ],
            'system_prompt' => AssistantFieldRules::text(),
            'greeting' => AssistantFieldRules::text(),
            'description' => AssistantFieldRules::text(),
            'detail_description' => AssistantFieldRules::text(),
            'allow_remix' => ['boolean'],
            'allow_model_select' => ['boolean'],
            'assistant_category' => ['nullable', JsonApiRule::toOne()],
            'model' => AssistantFieldRules::text(),
            'capabilities' => [
                'array',
                'distinct',
                $this->capabilityEntryRule($capabilityRegistry, $modelFinder, $capabilityAvailability),
            ],
            'max_tokens' => ['integer', 'min:0'],
            'temp' => ['numeric', 'min:0', 'max:2'],
            'top_p' => ['numeric', 'min:0', 'max:1'],
            'ai_tools' => [JsonApiRule::toMany()],
            'assistant_tags' => [JsonApiRule::toMany()],
        ];

        if (! $this->isUpdating()) {
            return $rules;
        }

        foreach ($rules as $field => $fieldRules) {
            $prepend = ['sometimes'];
            if (\in_array($field, self::UPDATE_NULLABLE_FIELDS, true)) {
                $prepend[] = 'nullable';
            }
            $rules[$field] = array_merge($prepend, $fieldRules);
        }

        return $rules;
    }

    /**
     * Validates every new capabilities entry: a capability transfer string
     * ("capability:<key>:<native|auto|<tool-name>>") whose capability key is
     * declared in the registry and which the assistant's model can fulfil.
     *
     * Entries already stored on the assistant are not judged again unless the
     * request moves it to another model: the catalog may have moved on since
     * they were saved, which must not block unrelated updates.
     *
     * Concrete tool selections without a capability belong to the assistant's
     * `ai_tools` relationship, not to this attribute.
     */
    private function capabilityEntryRule(
        AiModelCapabilityRegistry $registry,
        ModelFinder $modelFinder,
        CapabilityAvailability $availability,
    ): \Closure {
        return function (string $attribute, mixed $value, \Closure $fail) use ($registry, $modelFinder, $availability): void {
            if (!\is_array($value) || [] === $value) {
                return;
            }

            $stored = $this->modelIsChanging() ? [] : $this->storedCapabilities();
            $model = $this->effectiveModel($modelFinder);

            foreach ($value as $entry) {
                if (\is_string($entry) && \in_array($entry, $stored, true)) {
                    continue;
                }

                $transferData = $this->capabilityTransferData($entry, $registry, $fail);

                if (null === $transferData || null === $transferData->innerTool || null === $model) {
                    continue;
                }

                if (!$availability->isFulfillable($model, $transferData->toolOrCapability, $transferData->innerTool)) {
                    $fail('The selected model cannot fulfil this capability selection.');
                }
            }
        };
    }

    /**
     * The parsed entry, or null (after failing) when it is not a capability
     * transfer string with a declared capability key.
     */
    private function capabilityTransferData(mixed $entry, AiModelCapabilityRegistry $registry, \Closure $fail): ToolTransferData|null
    {
        if (!\is_string($entry) || $entry === '') {
            $fail('The capabilities must be non-empty transfer strings.');

            return null;
        }

        try {
            $transferData = ToolTransferData::fromString($entry);
        } catch (\Throwable) {
            $fail('The capability string is not a valid tool transfer string.');

            return null;
        }

        if (!$transferData->isCapability()) {
            $fail('The capabilities only accept capability transfer strings (capability:<key>:<native|auto|<tool>).');

            return null;
        }

        if (!$registry->has($transferData->toolOrCapability)) {
            $fail('The capability references an unknown capability key.');

            return null;
        }

        return $transferData;
    }

    /**
     * The model the capabilities are stored with: the submitted one or, on
     * update, the assistant's current one. Null when none is set or it does
     * not resolve — fulfilment is not checked then, as the builder filters
     * nothing without a model either.
     */
    private function effectiveModel(ModelFinder $modelFinder): AiModel|null
    {
        $reference = $this->validationData()['model'] ?? null;

        if (!\is_string($reference) || $reference === '') {
            return null;
        }

        return $modelFinder->find($reference);
    }

    /**
     * Whether this update moves the assistant to another model — the one case
     * its stored capabilities are judged again, against the new model.
     */
    private function modelIsChanging(): bool
    {
        $assistant = $this->model();

        return $assistant instanceof Assistant
            && ($this->validationData()['model'] ?? null) !== $assistant->model;
    }

    /**
     * @return list<string>
     */
    private function storedCapabilities(): array
    {
        $assistant = $this->model();

        if (!$assistant instanceof Assistant) {
            return [];
        }

        return $assistant->capabilities ?? [];
    }

    /**
     * Excludes the current model from the handle uniqueness check on update so an
     * assistant can keep its own handle. Returns an empty string on create.
     */
    private function uniqueIdSuffix(): string
    {
        return $this->isUpdating()
            ? ',' . $this->model()?->id
            : '';
    }
}
