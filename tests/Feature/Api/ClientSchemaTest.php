<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantCategory;
use App\Models\Assistants\AssistantFeedback;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantSettingValue;
use App\Models\Assistants\AssistantTag;
use App\Models\User;
use LaravelJsonApi\Contracts\Schema\Schema as SchemaContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

#[CoversNothing()]
class ClientSchemaTest extends TestCase
{
    use RefreshDatabase;
    private User $user;
    private Assistant $assistant;
    private AssistantCategory $category;
    private AssistantTag $tag1;
    private AssistantTag $tag2;
    private AssistantSetting $settingLang;
    private AssistantSetting $settingFormality;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();

        $this->category = AssistantCategory::factory()->create(['text' => 'research']);

        $this->settingLang = AssistantSetting::factory()->create([
            'key' => 'language',
            'ui_options' => [
                ['value' => 'en', 'label' => 'English'],
                ['value' => 'de', 'label' => 'German'],
            ],
        ]);
        $this->settingFormality = AssistantSetting::factory()->create([
            'key' => 'formality',
            'ui_options' => [
                ['value' => 'casual', 'label' => 'Casual'],
                ['value' => 'balanced', 'label' => 'Balanced'],
                ['value' => 'professional', 'label' => 'Professional'],
                ['value' => 'academic', 'label' => 'Academic'],
            ],
        ]);

        // The schema generator introspects every schema; the ServiceLocator
        // refuses container fallback under PHPUnit unless asked (see
        // ServiceLocatorTrait), so enable it for the schemas resolved here.
        $this->app->afterResolving(SchemaContract::class, static function (object $schema): void {
            if (method_exists($schema, 'useServiceContainerFallback')) {
                $schema->useServiceContainerFallback(true);
            }
        });

        $this->assistant = Assistant::factory()->withDraft([
            'name' => 'Schema Test Assistant',
            'system_prompt' => 'You are a test assistant.',
            'greeting' => 'Hello from the schema test!',
            'description' => 'An assistant for testing client schema generation.',
            'detail_description' => 'Detailed description for schema test.',
            'allow_remix' => true,
            'allow_model_select' => false,
            'model' => 'gpt-4',
            'max_tokens' => 2048,
            'temp' => 0.7,
            'top_p' => 0.95,
            'category_id' => $this->category->id,
        ])->create([
            'handle' => 'schema-test',
            'creator_id' => $this->user->id,
        ]);

        $this->tag1 = AssistantTag::create(['text' => 'php']);
        $this->tag2 = AssistantTag::create(['text' => 'javascript']);
        $this->assistant->draft()->first()->assistantTags()->attach([$this->tag1->id, $this->tag2->id]);

        AssistantSettingValue::forceCreate([
            'assistant_version_id' => $this->assistant->draft()->value('id'),
            'setting_id' => $this->settingLang->id,
            'value' => 'en',
        ]);

        AssistantFeedback::forceCreate([
            'assistant_id' => $this->assistant->id,
            'user_id' => $this->user->id,
            'text' => 'Great assistant!',
        ]);

        AssistantReview::unguarded(fn () => AssistantReview::query()->create([
            'assistant_id' => $this->assistant->id,
            'status' => 'approved',
            'message' => null,
        ]));
    }

    public function testSchemaRequiresAuthentication(): void
    {
        $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')
            ->assertStatus(401);
    }

    public function testSchemaReturnsAllResourceTypes(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');

        $response->assertOk();

        $resources = $response->json('resources');

        $expectedTypes = [
            'assistants', 'assistant-avatars', 'assistant-categories',
            'assistant-settings', 'assistant-setting-values', 'users',
            'assistant-tags', 'assistant-user-prompts', 'ai-tools', 'mcp-servers',
            'ai-models', 'ai-providers',
            'assistant-reviews', 'assistant-versions', 'organizations', 'assistant-feedback',
            'assistant-submission-blocks',
        ];

        foreach ($expectedTypes as $type) {
            self::assertArrayHasKey($type, $resources, "Missing resource type: {$type}");
        }

        self::assertSame('1.0', $response->json('version'));
        self::assertNotNull($response->json('generatedAt'));
    }

    public function testSchemaTopLevelStructure(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');

        $response->assertOk()->assertJsonStructure([
            'version',
            'generatedAt',
            'resources',
        ]);
    }

    public function testAssistantResourceStructure(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $a = $response->json('resources.assistants');

        self::assertSame('assistants', $a['type']);
        self::assertSame('Assistants', $a['displayName']);

        $requiredKeys = ['type', 'displayName', 'endpoints',
            'attributes', 'relationships', 'actions', 'filters', 'sortable', 'includable'];

        foreach ($requiredKeys as $key) {
            self::assertArrayHasKey($key, $a, "Missing key: {$key}");
        }
    }

    public function testAssistantEndpoints(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $endpoints = $response->json('resources.assistants.endpoints');

        $expected = ['list', 'create', 'read', 'update', 'delete'];

        foreach ($expected as $name) {
            self::assertArrayHasKey($name, $endpoints);
            self::assertArrayHasKey('method', $endpoints[$name]);
            self::assertArrayHasKey('url', $endpoints[$name]);
        }

        self::assertSame('GET', $endpoints['list']['method']);
        self::assertSame('/api/hawki/v1/assistants', $endpoints['list']['url']);
        self::assertTrue($endpoints['list']['allowed']);
        self::assertSame('POST', $endpoints['create']['method']);
        self::assertSame('PATCH', $endpoints['update']['method']);
        self::assertSame('/api/hawki/v1/assistants/{id}', $endpoints['update']['url']);
        self::assertSame('DELETE', $endpoints['delete']['method']);
        self::assertTrue($endpoints['update']['allowed']);
        self::assertTrue($endpoints['delete']['allowed']);
        self::assertTrue($endpoints['read']['allowed']);
    }

    public function testAssistantAttributesExist(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $attrs = $response->json('resources.assistants.attributes');

        // The identity carries its handle, timestamps, and the computed lock.
        foreach (['handle', 'created_at', 'updated_at', 'is_favorite', 'draft_locked', 'lock_reason'] as $field) {
            self::assertArrayHasKey($field, $attrs, "Missing attribute: {$field}");
        }

        // Content lives on the content rows, never on the identity.
        foreach (['name', 'system_prompt', 'release_stage', 'requested_release_stage', 'model'] as $field) {
            self::assertArrayNotHasKey($field, $attrs, "Content attribute {$field} must not appear on the identity");
        }

        // Every attribute must have a type
        foreach ($attrs as $name => $attr) {
            self::assertArrayHasKey('type', $attr, "Attribute '{$name}' missing type");
        }
    }

    public function testContentRowAttributesExist(): void
    {
        $this->actingAsUser($this->user);

        $attrs = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistant-versions.attributes');

        foreach ([
            'name', 'system_prompt', 'greeting', 'description', 'detail_description',
            'allow_remix', 'allow_model_select', 'model', 'max_tokens', 'temp', 'top_p',
            'release_state', 'version', 'release_stage', 'release_note', 'warning',
            'published_at', 'draft_locked', 'created_at', 'updated_at',
        ] as $field) {
            self::assertArrayHasKey($field, $attrs, "Missing attribute: {$field}");
        }

        // The change-log concepts died with the snapshot rows.
        foreach (['text', 'changed_keys', 'payload'] as $field) {
            self::assertArrayNotHasKey($field, $attrs, "Removed attribute {$field} must not appear");
        }
    }


    public function testAttributeTypes(): void
    {
        $this->actingAsUser($this->user);

        $identity = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants.attributes');

        self::assertSame('string', $identity['handle']['type']);
        self::assertSame('boolean', $identity['draft_locked']['type']);
        self::assertSame('boolean', $identity['is_favorite']['type']);
        self::assertSame('datetime', $identity['created_at']['type']);
        self::assertSame('datetime', $identity['updated_at']['type']);

        $attrs = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistant-versions.attributes');

        self::assertSame('string', $attrs['name']['type']);
        self::assertSame('string', $attrs['system_prompt']['type']);
        self::assertSame('boolean', $attrs['allow_remix']['type']);
        self::assertSame('boolean', $attrs['allow_model_select']['type']);
        self::assertSame('enum', $attrs['release_state']['type']);
        self::assertSame('enum', $attrs['release_stage']['type']);
        self::assertSame('number', $attrs['max_tokens']['type']);
        self::assertSame('number', $attrs['temp']['type']);
        self::assertSame('number', $attrs['top_p']['type']);
        self::assertSame('number', $attrs['version']['type']);
        self::assertSame('boolean', $attrs['draft_locked']['type']);
        self::assertSame('datetime', $attrs['published_at']['type']);
    }


    public function testReadonlyAttributes(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $identity = $response->json('resources.assistants.attributes');
        $attrs = $response->json('resources.assistant-versions.attributes');

        foreach (['created_at', 'updated_at', 'is_favorite', 'draft_locked', 'lock_reason'] as $field) {
            self::assertTrue($identity[$field]['readOnly'], "{$field} must be readOnly");
        }

        foreach (['release_state', 'version', 'release_stage', 'release_note', 'published_at', 'draft_locked'] as $field) {
            self::assertTrue($attrs[$field]['readOnly'], "{$field} must be readOnly");
        }

        // Writable fields must NOT be readOnly
        self::assertArrayNotHasKey('readOnly', $identity['handle']);
        self::assertArrayNotHasKey('readOnly', $attrs['name']);
        self::assertArrayNotHasKey('readOnly', $attrs['system_prompt']);
        self::assertArrayNotHasKey('readOnly', $attrs['warning']);
    }


    public function testAttributeConstraints(): void
    {
        $this->actingAsUser($this->user);

        $attrs = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistant-versions.attributes');

        // String constraint
        self::assertSame(255, $attrs['name']['constraints']['maxLength']);

        // Enum constraints
        self::assertSame(
            ['draft', 'private', 'organizational', 'federated'],
            $attrs['release_stage']['constraints']['values'],
        );
        self::assertSame(
            ['draft', 'approved', 'release'],
            $attrs['release_state']['constraints']['values'],
        );

        // Numeric constraints
        self::assertSame(0, $attrs['max_tokens']['constraints']['minimum']);
        self::assertTrue($attrs['max_tokens']['constraints']['integer']);

        self::assertSame(0, $attrs['temp']['constraints']['minimum']);
        self::assertSame(2, $attrs['temp']['constraints']['maximum']);

        self::assertSame(0, $attrs['top_p']['constraints']['minimum']);
        self::assertSame(1, $attrs['top_p']['constraints']['maximum']);
    }


    public function testResourceJsonSchemaBlock(): void
    {
        $this->actingAsUser($this->user);

        $schema = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistant-versions.schema');

        self::assertSame('object', $schema['type']);

        $properties = $schema['properties'];

        self::assertSame('string', $properties['name']['type']);
        self::assertSame(255, $properties['name']['maxLength']);

        self::assertSame('string', $properties['release_stage']['type']);
        self::assertSame(
            ['draft', 'private', 'organizational', 'federated'],
            $properties['release_stage']['enum'],
        );

        self::assertSame('integer', $properties['max_tokens']['type']);
        self::assertSame(0, $properties['max_tokens']['minimum']);

        self::assertSame('number', $properties['temp']['type']);
        self::assertSame(0, $properties['temp']['minimum']);
        self::assertSame(2, $properties['temp']['maximum']);

        self::assertSame('boolean', $properties['allow_remix']['type']);

        // Relationships keep their resource-identifier write shape and stay out of the attribute schema.
        self::assertArrayNotHasKey('assistant_category', $properties);
        self::assertArrayNotHasKey('ai_tools', $properties);

        // Content-row attributes are all optional, so no required list is emitted.
        self::assertArrayNotHasKey('required', $schema);
    }


    public function testAttributeDefaults(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $attrs = $response->json('resources.assistant-versions.attributes');
        $schema = $response->json('resources.assistant-versions.schema');

        // Defaults come from the model's declared attribute defaults.
        self::assertSame('', $attrs['name']['default']);
        self::assertFalse($attrs['allow_remix']['default']);
        self::assertSame('draft', $attrs['release_state']['default']);
        self::assertSame('draft', $attrs['release_stage']['default']);
        self::assertSame(0, $attrs['max_tokens']['default']);
        self::assertSame(0, $attrs['version']['default']);

        // Fields without a model default carry no default key.
        self::assertArrayNotHasKey('default', $attrs['warning']);

        // The JSON-Schema block mirrors the defaults.
        self::assertSame('', $schema['properties']['name']['default']);
        self::assertSame(0, $schema['properties']['max_tokens']['default']);
    }


    public function testWritableOnResourceAttributes(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $identity = $response->json('resources.assistants.attributes');
        $attrs = $response->json('resources.assistant-versions.attributes');

        // The identity's single writable attribute.
        self::assertSame([['method' => 'PATCH', 'path' => '/api/hawki/v1/assistants/{id}']], $identity['handle']['writable_on']);

        // Content is written on the content row.
        $row = [['method' => 'PATCH', 'path' => '/api/hawki/v1/assistant-versions/{id}']];
        foreach (['name', 'system_prompt', 'greeting', 'description', 'detail_description', 'allow_remix', 'allow_model_select', 'model', 'max_tokens', 'temp', 'top_p', 'warning'] as $field) {
            self::assertSame($row, $attrs[$field]['writable_on'], "{$field} must be writable on the content row");
        }
    }


    public function testWritableOnActionOnlyAttributes(): void
    {
        $this->actingAsUser($this->user);

        $attrs = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants.attributes');

        // is_favorite is computed (readOnly), managed via self-service actions.
        self::assertSame(
            [
                ['method' => 'POST', 'path' => '/api/hawki/v1/assistants/{id}/actions/favorite'],
                ['method' => 'DELETE', 'path' => '/api/hawki/v1/assistants/{id}/actions/favorite'],
            ],
            $attrs['is_favorite']['writable_on'],
        );

        // The derived lock is read-only state with no write path at all.
        self::assertArrayNotHasKey('writable_on', $attrs['draft_locked']);
        self::assertArrayNotHasKey('writable_on', $attrs['lock_reason']);
    }


    public function testReadonlyAttributesHaveNoWritableOn(): void
    {
        $this->actingAsUser($this->user);

        $attrs = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistant-versions.attributes');

        foreach (['created_at', 'updated_at', 'release_state', 'version', 'release_stage', 'release_note', 'published_at', 'draft_locked'] as $field) {
            self::assertArrayNotHasKey('writable_on', $attrs[$field], "{$field} must not be writable");
        }
    }


    public function testRelationshipsExist(): void
    {
        $this->actingAsUser($this->user);

        $rels = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants.relationships');

        $expected = [
            'draft', 'release', 'pending_release', 'reviews', 'assistant_category',
            'creator', 'remix_creator', 'remixed_assistant', 'organization', 'shared_users', 'assistant_feedback',
        ];

        foreach ($expected as $rel) {
            self::assertArrayHasKey($rel, $rels, "Missing relationship: {$rel}");
        }

        self::assertCount(\count($expected), $rels, 'identity relationships');
    }

    public function testContentRowRelationshipsExist(): void
    {
        $this->actingAsUser($this->user);

        $rels = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistant-versions.relationships');

        $expected = [
            'assistant_category', 'assistant_avatar', 'assistant_setting_values', 'assistant_user_prompts',
            'ai_tools', 'assistant_tags', 'assistant_attachments', 'reviews', 'assistant',
        ];

        foreach ($expected as $rel) {
            self::assertArrayHasKey($rel, $rels, "Missing relationship: {$rel}");
        }

        self::assertCount(\count($expected), $rels, 'content-row relationships');
    }


    public function testRelationshipCardinality(): void
    {
        $this->actingAsUser($this->user);

        $rels = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants.relationships');

        self::assertSame('toOne', $rels['assistant_category']['cardinality']);
        self::assertSame('toOne', $rels['draft']['cardinality']);
        self::assertSame('toOne', $rels['release']['cardinality']);
        self::assertSame('toOne', $rels['pending_release']['cardinality']);
        self::assertSame('toOne', $rels['creator']['cardinality']);
        self::assertSame('toMany', $rels['reviews']['cardinality']);
        self::assertSame('toMany', $rels['assistant_feedback']['cardinality']);
        self::assertSame('toMany', $rels['shared_users']['cardinality']);
    }


    public function testRelationshipTypes(): void
    {
        $this->actingAsUser($this->user);

        $rels = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants.relationships');

        self::assertSame('assistant-categories', $rels['assistant_category']['type']);
        self::assertSame('assistant-versions', $rels['draft']['type']);
        self::assertSame('assistant-versions', $rels['release']['type']);
        self::assertSame('assistant-versions', $rels['pending_release']['type']);
        self::assertSame('assistant-reviews', $rels['reviews']['type']);
        self::assertSame('users', $rels['creator']['type']);
    }


    public function testRelationshipWritableOn(): void
    {
        $this->actingAsUser($this->user);

        $resources = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources');

        // No identity relationship is writable.
        foreach ($resources['assistants']['relationships'] as $name => $rel) {
            self::assertArrayNotHasKey('writable_on', $rel, "identity relationship '{$name}' must be readOnly");
        }

        $rows = $resources['assistant-versions']['relationships'];

        self::assertSame([
            ['method' => 'PATCH', 'path' => '/api/hawki/v1/assistant-versions/{id}'],
            ['method' => 'PATCH', 'path' => '/api/hawki/v1/assistant-versions/{id}/relationships/assistant-category'],
        ], $rows['assistant_category']['writable_on']);

        self::assertSame([
            ['method' => 'PATCH', 'path' => '/api/hawki/v1/assistant-versions/{id}'],
            ['method' => 'POST', 'path' => '/api/hawki/v1/assistant-versions/{id}/relationships/ai-tools'],
            ['method' => 'DELETE', 'path' => '/api/hawki/v1/assistant-versions/{id}/relationships/ai-tools'],
            ['method' => 'PATCH', 'path' => '/api/hawki/v1/assistant-versions/{id}/relationships/ai-tools'],
        ], $rows['ai_tools']['writable_on']);

        self::assertSame([
            ['method' => 'PATCH', 'path' => '/api/hawki/v1/assistant-versions/{id}'],
            ['method' => 'POST', 'path' => '/api/hawki/v1/assistant-versions/{id}/relationships/assistant-tags'],
            ['method' => 'DELETE', 'path' => '/api/hawki/v1/assistant-versions/{id}/relationships/assistant-tags'],
            ['method' => 'PATCH', 'path' => '/api/hawki/v1/assistant-versions/{id}/relationships/assistant-tags'],
        ], $rows['assistant_tags']['writable_on']);

        // Content children ride the row's document only.
        foreach (['assistant_avatar', 'assistant_setting_values', 'assistant_user_prompts', 'assistant_attachments', 'reviews', 'assistant'] as $name) {
            self::assertArrayNotHasKey('writable_on', $rows[$name], "relationship '{$name}' must be readOnly");
        }
    }


    public function testRelationshipEndpoints(): void
    {
        $this->actingAsUser($this->user);

        $rels = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants.relationships');

        // Every relationship must have a fetch endpoint
        foreach ($rels as $name => $rel) {
            self::assertArrayHasKey('fetch', $rel['endpoints'], "Relationship '{$name}' missing fetch endpoint");
            self::assertSame('GET', $rel['endpoints']['fetch']['method']);
            self::assertStringContainsString('{id}/' . str_replace('_', '-', $name), str_replace('_', '-', $rel['endpoints']['fetch']['url']));
        }
    }


    public function testWriteOnlyResourcesDoNotAdvertiseRelationshipFetch(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');

        // assistant-feedback exposes the assistant + user relationships only for
        // writes; neither has a fetch endpoint advertised to the client.
        $feedbackRels = $response->json('resources.assistant-feedback.relationships');
        self::assertArrayNotHasKey('endpoints', $feedbackRels['assistant']);
        self::assertArrayNotHasKey('endpoints', $feedbackRels['user']);

        // assistant-user-prompts likewise exposes its content row only for writes.
        $promptRels = $response->json('resources.assistant-user-prompts.relationships');
        self::assertArrayNotHasKey('endpoints', $promptRels['assistant_version']);
    }

    public function testActionsExist(): void
    {
        $this->actingAsUser($this->user);

        $actions = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants.actions');

        foreach (['remix', 'favorite', 'attachment', 'release', 'unpublish', 'abort-release'] as $name) {
            self::assertArrayHasKey($name, $actions, "Missing action: {$name}");
        }

        // Rollback died with the version snapshots.
        self::assertArrayNotHasKey('rollback', $actions);
    }

    public function testReviewTransitionActionsExist(): void
    {
        $this->actingAsUser($this->user);

        $transitions = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistant-reviews.transitions');

        self::assertSame(
            ['open', 'approve', 'deny', 'cancel', 'abort'],
            array_column($transitions, 'name'),
        );
        self::assertSame('POST', $transitions[0]['method']);
        self::assertSame('/api/hawki/v1/assistant-reviews/{id}/transitions/open', $transitions[0]['url']);

        // Only review decisions are state-machine transitions on the wire.
        $assistants = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants');
        self::assertArrayNotHasKey('transitions', $assistants);
        self::assertArrayNotHasKey('transitions', $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistant-versions'));
    }


    public function testActionStructure(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $actions = $response->json('resources.assistants.actions');

        foreach ($actions as $name => $action) {
            self::assertArrayHasKey('method', $action);
            self::assertArrayHasKey('url', $action);
            self::assertArrayHasKey('allowed', $action);
            self::assertContains($action['method'], ['POST', 'DELETE']);
            self::assertTrue($action['allowed'], "Action '{$name}' should be allowed for authenticated user");
        }
    }

    public function testActionUrls(): void
    {
        $this->actingAsUser($this->user);

        $actions = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants.actions');

        self::assertSame('/api/hawki/v1/assistants/{id}/actions/remix', $actions['remix']['url']);
        self::assertSame('/api/hawki/v1/assistants/{id}/actions/favorite', $actions['favorite']['url']);
        self::assertSame('/api/hawki/v1/assistants/{id}/actions/attachment', $actions['attachment']['url']);
        self::assertSame('/api/hawki/v1/assistants/{id}/actions/release', $actions['release']['url']);
        self::assertSame('/api/hawki/v1/assistants/{id}/actions/unpublish', $actions['unpublish']['url']);
        self::assertSame('/api/hawki/v1/assistants/{id}/actions/abort-release', $actions['abort-release']['url']);
    }


    public function testActionInputSchemas(): void
    {
        $this->actingAsUser($this->user);

        $actions = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants.actions');

        // The release action takes the target stage and an optional note.
        self::assertArrayHasKey('input', $actions['release']);

        // Aborting a private release carries no body.
        self::assertArrayNotHasKey('input', $actions['abort-release']);
    }


    public function testFilters(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $filters = $response->json('resources.assistants.filters');

        self::assertIsArray($filters);
        self::assertNotEmpty($filters);

        $filterNames = array_column($filters, 'name');
        self::assertContains('filter[assistant_category]', $filterNames);
        self::assertContains('filter[name]', $filterNames);
        self::assertContains('filter[is_favorite]', $filterNames);
        self::assertContains('filter[release_stage]', $filterNames);
    }

    public function testSortable(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $sortable = $response->json('resources.assistants.sortable');

        self::assertContains('id', $sortable);
        self::assertContains('created_at', $sortable);
        self::assertContains('updated_at', $sortable);
    }

    public function testIncludable(): void
    {
        $this->actingAsUser($this->user);

        $includable = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')->json('resources.assistants.includable');

        self::assertContains('assistant_category', $includable);
        self::assertContains('creator', $includable);
        self::assertContains('draft', $includable);
        self::assertContains('release', $includable);
        self::assertContains('pending_release', $includable);
        self::assertContains('reviews', $includable);
        self::assertContains('assistant_feedback', $includable);

        // The content children moved to the content row.
        self::assertNotContains('assistant_tags', $includable);
        self::assertNotContains('assistant_versions', $includable);
        self::assertNotContains('assistant_review', $includable);
    }


    public function testAuthenticatedEndpointAllowed(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $endpoints = $response->json('resources.assistants.endpoints');

        self::assertTrue($endpoints['create']['allowed']);
        self::assertTrue($endpoints['list']['allowed']);
        self::assertTrue($endpoints['read']['allowed']);
        self::assertTrue($endpoints['update']['allowed']);
        self::assertTrue($endpoints['delete']['allowed']);
    }

    public function testUnauthenticatedActionsNotAllowed(): void
    {
        $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema')
            ->assertStatus(401);
    }

    public function testNonAuthorizableResourcesHaveAllEndpointsAllowed(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $resources = $response->json('resources');

        // Tags has no authorization (authorizable() returns false); now only index/show.
        self::assertTrue($resources['assistant-tags']['endpoints']['list']['allowed']);

        // Categories has only index/show (no create endpoint)
        self::assertTrue($resources['assistant-categories']['endpoints']['list']['allowed']);
    }

    public function testOtherResourceTypesHaveBasicStructure(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $resources = $response->json('resources');

        // Resources without standalone CRUD routes (relationship-only).
        $relationOnly = ['ai-conv-messages', 'organizations', 'attachments', 'assistant-attachments'];

        foreach ($resources as $type => $resource) {
            self::assertArrayHasKey('type', $resource, "Type '{$type}' missing type field");
            self::assertArrayHasKey('attributes', $resource);
            self::assertArrayHasKey('filters', $resource);
            self::assertArrayHasKey('sortable', $resource);
            self::assertArrayHasKey('includable', $resource);

            self::assertSame($type, $resource['type']);

            if (\in_array($type, $relationOnly, true)) {
                self::assertArrayNotHasKey('endpoints', $resource, "Type '{$type}' should not have standalone endpoints");
            } else {
                self::assertArrayHasKey('endpoints', $resource, "Type '{$type}' missing endpoints");
            }
        }
    }

    public function testRelationshipOnlyResourcesHaveNoStandaloneEndpoints(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $resources = $response->json('resources');

        $relationOnly = ['ai-conv-messages', 'organizations', 'attachments', 'assistant-attachments'];

        foreach ($relationOnly as $type) {
            self::assertArrayHasKey($type, $resources, "Missing resource: {$type}");
            self::assertArrayNotHasKey(
                'endpoints',
                $resources[$type],
                "'{$type}' should not have standalone endpoints",
            );
            self::assertSame($type, $resources[$type]['type']);
            self::assertArrayHasKey('attributes', $resources[$type]);
            self::assertArrayHasKey('filters', $resources[$type]);
            self::assertArrayHasKey('sortable', $resources[$type]);
            self::assertArrayHasKey('includable', $resources[$type]);
        }
    }

    public function testEnumsOnOtherResources(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');
        $resources = $response->json('resources');

        // ai-model-statuses was removed in v2.5 — verify it's absent
        self::assertArrayNotHasKey('ai-model-statuses', $resources);
    }

    public function testSchemaResponseIsValidJson(): void
    {
        $this->actingAsUser($this->user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants/schema');

        $response->assertOk();
        self::assertJson($response->getContent());
    }
}
