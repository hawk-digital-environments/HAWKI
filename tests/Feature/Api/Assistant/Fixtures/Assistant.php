<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant\Fixtures;

use App\Models\Ai\AiModel;
use App\Models\Ai\AiProvider;
use App\Models\Ai\AiTool;
use App\Models\User;
use App\Services\Ai\Models\Capabilities\Values\NativeAiModelCapabilities;
use App\Services\Ai\Models\Flags\Values\AiModelFlags;
use App\Services\Ai\Models\Limits\Values\NullAiModelLimits;
use App\Services\Ai\Models\Pricing\Values\NullPricing;
use App\Services\Ai\Models\Settings\Values\AiModelSettings;
use App\Services\Ai\Values\OnlineStatus;
use App\Services\System\UsageTypes\Contracts\WellKnownUsageTypes;
use Illuminate\Support\Facades\DB;

trait Assistant
{
    /**
     * Default content attributes of a content row (draft / release).
     */
    private function createPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Test Assistant',
            'system_prompt' => 'You are a helpful assistant.',
            'greeting' => 'Hello!',
            'description' => 'A test assistant.',
            'detail_description' => 'Detailed description here.',
            'allow_remix' => true,
            'allow_model_select' => false,
            'model' => 'gpt-4',
            'max_tokens' => 2048,
            'temp' => 0.7,
            'top_p' => 0.9,
        ], $overrides);
    }

    /**
     * Relationship members shared by content-row payloads.
     */
    private function createRelationships(array $rels = []): array
    {
        $defaults = [];

        if (isset($rels['assistant_category'])) {
            $defaults['assistant_category'] = ['data' => ['type' => 'assistant-categories', 'id' => (string) $rels['assistant_category']]];
        }

        if (isset($rels['assistant_tags'])) {
            $defaults['assistant_tags'] = ['data' => array_map(static fn ($id) => ['type' => 'assistant-tags', 'id' => (string) $id], $rels['assistant_tags'])];
        }

        if (isset($rels['ai_tools'])) {
            $defaults['ai_tools'] = ['data' => array_map(static fn ($id) => ['type' => 'ai-tools', 'id' => (string) $id], $rels['ai_tools'])];
        }

        return $defaults;
    }

    /**
     * `POST /assistants` — the identity carries only `handle`; the backend
     * seeds the empty draft row.
     */
    private function identityPayload(array $overrides = []): array
    {
        $data = ['type' => 'assistants'];

        if ([] !== $overrides) {
            $data['attributes'] = $overrides;
        }

        return ['data' => $data];
    }

    /**
     * A content-row document (`assistant-versions`): PATCH the draft's
     * content, or POST to create a draft for the identity in `assistant`.
     */
    private function versionPayload(?int $versionId, array $attributes = [], array $relationships = []): array
    {
        $data = ['type' => 'assistant-versions'];

        if (null !== $versionId) {
            $data['id'] = (string) $versionId;
        }

        if ([] !== $attributes) {
            $data['attributes'] = $attributes;
        }

        if ([] !== $relationships) {
            $data['relationships'] = $relationships;
        }

        return ['data' => $data];
    }

    /**
     * @return array{data: array{type: string, id: string}}
     */
    private function toOne(string $type, int|string $id): array
    {
        return ['data' => ['type' => $type, 'id' => (string) $id]];
    }

    /**
     * @param list<int|string> $ids
     *
     * @return array{data: list<array{type: string, id: string}>}
     */
    private function toMany(string $type, array $ids): array
    {
        return ['data' => array_map(static fn ($id): array => ['type' => $type, 'id' => (string) $id], $ids)];
    }

    /**
     * A discoverable test tool linked to an active tool-calling model, so
     * relationship reads/writes do not 404.
     */
    private function createAiTool(?string $capability = null, ?AiModel $model = null): AiTool
    {
        $serverId = DB::table('mcp_servers')->insertGetId([
            'url' => 'https://example.com/mcp/' . uniqid(),
            'server_label' => 'Test Server ' . uniqid(),
            'api_key' => 'test-key',
            'timeouts' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $attributes = [
            'type' => 'function',
            'name' => 'test_tool_' . uniqid(),
            'description' => 'A test tool',
            'active' => true,
            'access_rule' => 'internal_search',
            'mcp_server_id' => $serverId,
        ];

        if (null !== $capability) {
            $attributes['capability'] = $capability;
        }

        $tool = AiTool::create($attributes);

        $model ??= $this->createAiModel();

        $model->tools()->attach($tool->id, ['type' => 'manual']);

        return $tool;
    }

    /**
     * An active tool-calling model of an active OpenAI-adapter provider, with
     * the given native capabilities.
     */
    private function createAiModel(array $nativeCapabilities = []): AiModel
    {
        $provider = AiProvider::create([
            'provider_id' => 'assistant-fixture-' . uniqid(),
            'name' => 'Assistant fixture provider',
            'active' => true,
            'adapter_key' => 'openai',
            'api_url' => 'https://example.invalid',
            'api_key' => 'test-only',
        ]);

        $model = AiModel::create([
            'model_id' => 'assistant-fixture-' . uniqid(),
            'label' => 'Assistant fixture model',
            'provider_id' => $provider->id,
            'active' => true,
            'status' => OnlineStatus::ONLINE,
            'flags' => AiModelFlags::fromArray([]),
            'limits' => new NullAiModelLimits(),
            'pricing' => new NullPricing(),
            'settings' => AiModelSettings::fromArray(['tool_calling' => true, 'native_capabilities' => true]),
            'native_capabilities' => NativeAiModelCapabilities::fromArray($nativeCapabilities),
        ]);
        $model->usageRules()->create(['usage_type' => WellKnownUsageTypes::MAIN_APP]);

        return $model;
    }
}
