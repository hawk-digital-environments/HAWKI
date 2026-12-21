<?php

declare(strict_types=1);

namespace App\JsonApi\V1\AssistantVersions;

use App\Models\Ai\AiModel;
use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantVersion;
use App\Services\Ai\Agents\Implementations\Chat\Values\ToolTransferData;
use App\Services\Ai\Models\Capabilities\AiModelCapabilityRegistry;
use App\Services\Ai\Models\Identifiers\ModelFinder;
use App\Services\Ai\Tools\CapabilityAvailability;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Values\AssistantFieldRules;
use App\Services\Assistant\Values\AssistantReleaseState;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LaravelJsonApi\Laravel\Http\Requests\ResourceRequest;
use LaravelJsonApi\Validation\Rule as JsonApiRule;

/**
 * Store names the identity (relationship `assistant`) whose draft is
 * created; update writes the content fields of a draft row — or, on a
 * release row, `warning` only. Which row may take which write is enforced
 * in AssistantVersionsController::updating() and the policy.
 */
class AssistantVersionRequest extends ResourceRequest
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

    /** The attribute keys that make up a row's content, writable on draft rows only. */
    private const CONTENT_ATTRIBUTES = [
        'name', 'system_prompt', 'greeting', 'description', 'detail_description',
        'allow_remix', 'allow_model_select', 'model', 'capabilities',
        'max_tokens', 'temp', 'top_p',
    ];

    /** The relationships that belong to a row's content, writable on draft rows only. */
    private const CONTENT_RELATIONSHIPS = ['assistant_category', 'ai_tools', 'assistant_tags'];

    /** The keys a live release row takes: the author's or an org admin's warning. */
    private const RELEASE_WRITABLE_ATTRIBUTES = ['warning'];

    public function rules(
        AiModelCapabilityRegistry $capabilityRegistry,
        ModelFinder $modelFinder,
        CapabilityAvailability $capabilityAvailability,
        AssistantRepository $assistants,
    ): array {
        if ($this->isCreating()) {
            return [
                'assistant' => [
                    'required',
                    JsonApiRule::toOne(),
                    static function (string $attribute, mixed $value, \Closure $fail) use ($assistants): void {
                        $id = $value['id'] ?? null;
                        if (null === $id || !$assistants->exists((int) $id)) {
                            $fail('The selected assistant does not exist.');
                        }
                    },
                ],
            ];
        }

        if ($this->isModifyingRelationship()) {
            // Relationship endpoints validate the relation they write.
            return [
                'ai_tools' => [JsonApiRule::toMany()],
                'assistant_tags' => [JsonApiRule::toMany()],
            ];
        }

        $rules = [];

        foreach ($this->contentRules($capabilityRegistry, $modelFinder, $capabilityAvailability) as $field => $fieldRules) {
            $prepend = ['sometimes'];
            if (\in_array($field, self::UPDATE_NULLABLE_FIELDS, true)) {
                $prepend[] = 'nullable';
            }
            $rules[$field] = array_merge($prepend, $fieldRules);
        }

        $rules['warning'] = ['sometimes', 'nullable', 'string', 'max:2000'];

        return $rules;
    }

    /**
     * The keys this update writes, attributes and relationships alike.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public function writtenKeys(): array
    {
        return [$this->keysOf('data.attributes'), $this->keysOf('data.relationships')];
    }

    /**
     * Whether a write of these keys may land on a row in the given state: its
     * content on a draft, `warning` only on a live release, nothing on a row in
     * the release pipeline.
     *
     * @param list<string> $attributeKeys
     * @param list<string> $relationshipKeys
     */
    public static function writeAllowedOn(AssistantReleaseState $state, array $attributeKeys, array $relationshipKeys): bool
    {
        if (AssistantReleaseState::RELEASE === $state) {
            return [] === $relationshipKeys
                && [] === array_diff($attributeKeys, self::RELEASE_WRITABLE_ATTRIBUTES);
        }

        return AssistantReleaseState::DRAFT === $state
            && [] === array_diff($attributeKeys, self::CONTENT_ATTRIBUTES)
            && [] === array_diff($relationshipKeys, self::CONTENT_RELATIONSHIPS);
    }

    /**
     * @return list<string>
     */
    private function keysOf(string $path): array
    {
        $value = $this->json($path);

        return \is_array($value) ? array_keys($value) : [];
    }

    /**
     * The content fields of a row, without update presence modifiers.
     *
     * @return array<string, mixed>
     */
    public function contentRules(
        AiModelCapabilityRegistry $capabilityRegistry,
        ModelFinder $modelFinder,
        CapabilityAvailability $capabilityAvailability,
    ): array {
        return [
            'name' => AssistantFieldRules::name(),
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
    }

    /**
     * The identity whose draft is created — the `assistant` relationship of
     * the store document.
     */
    public function identity(AssistantRepository $assistants): Assistant
    {
        $id = (int) $this->validated('assistant')['id'];

        return $assistants->findOne($id) ?? throw (new ModelNotFoundException)->setModel(Assistant::class, [$id]);
    }

    /**
     * Validates every new capabilities entry: a capability transfer string
     * ("capability:<key>:<native|auto|<tool-name>>") whose capability key is
     * declared in the registry and which the row's model can fulfil.
     *
     * Entries already stored on the row are not judged again unless the
     * request moves it to another model: the catalog may have moved on since
     * they were saved, which must not block unrelated updates.
     *
     * Concrete tool selections without a capability belong to the row's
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
     * update, the row's current one. Null when none is set or it does not
     * resolve — fulfilment is not checked then, as the builder filters
     * nothing without a model either.
     */
    private function effectiveModel(ModelFinder $modelFinder): AiModel|null
    {
        $reference = $this->validationData()['model'] ?? $this->model()?->model;

        if (!\is_string($reference) || $reference === '') {
            return null;
        }

        return $modelFinder->find($reference);
    }

    /**
     * Whether this update moves the row to another model — the one case its
     * stored capabilities are judged again, against the new model.
     */
    private function modelIsChanging(): bool
    {
        return ($this->validationData()['model'] ?? null) !== $this->model()?->model;
    }

    /**
     * @return list<string>
     */
    private function storedCapabilities(): array
    {
        $version = $this->model();

        return $version instanceof AssistantVersion ? ($version->capabilities ?? []) : [];
    }
}
