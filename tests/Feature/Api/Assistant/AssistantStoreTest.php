<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantCategory;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Events\AssistantCreatedEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

#[CoversNothing()]
class AssistantStoreTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    public function testGuestCannotCreateAssistant(): void
    {
        $this->jsonApiRaw('post', '/api/hawki/v1/assistants', $this->identityPayload(['handle' => 'guest-assistant']))
            ->assertStatus(401)
            ->assertJson(['errors' => [['detail' => 'Unauthenticated.']]]);
    }

    public function testCanCreateAssistant(): void
    {
        Event::fake(AssistantCreatedEvent::class);

        $user = User::factory()->create();
        $org = Organization::create(['name' => 'Test Org']);
        $org->users()->attach($user);
        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('post', '/api/hawki/v1/assistants', $this->identityPayload([
            'handle' => 'test-assistant',
        ]))
            ->assertCreated();

        Event::assertDispatched(AssistantCreatedEvent::class);

        $this->assertDatabaseHas('assistants', [
            'handle' => 'test-assistant',
            'creator_id' => $user->id,
            'remixed_creator_id' => null,
        ]);

        $assistant = Assistant::first();
        self::assertNotNull($assistant->organization_id);

        // The identity is born with one empty, unlocked draft row.
        $this->assertDatabaseHas('assistant_versions', [
            'assistant_id' => $assistant->id,
            'release_state' => 'draft',
            'release_stage' => 'draft',
            'name' => '',
            'system_prompt' => '',
            'greeting' => '',
            'description' => '',
            'detail_description' => '',
            'allow_remix' => false,
            'allow_model_select' => false,
            'model' => '',
            'max_tokens' => 0,
            'temp' => 0,
            'top_p' => 0,
        ]);
        self::assertSame(1, $assistant->assistantVersions()->count());

        $response->assertJson([
            'data' => [
                'id' => (string) $assistant->id,
                'type' => 'assistants',
                'attributes' => [
                    'handle' => 'test-assistant',
                    'draft_locked' => false,
                    'lock_reason' => null,
                    'is_favorite' => false,
                    'created_at' => $assistant->created_at->toJson(),
                    'updated_at' => $assistant->updated_at->toJson(),
                ],
            ],
        ]);

        // The content is written afterwards, on the draft row.
        $draftId = (int) $assistant->draft()->first()->id;
        $content = $this->createPayload(['name' => 'Test Assistant']);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draftId}", $this->versionPayload($draftId, $content))
            ->assertOk();

        $this->assertDatabaseHas('assistant_versions', ['id' => $draftId] + $content);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=draft")
            ->assertOk()
            ->assertJson([
                'data' => [
                    'relationships' => [
                        'draft' => [
                            'data' => ['type' => 'assistant-versions', 'id' => (string) $draftId],
                        ],
                    ],
                ],
                'included' => [
                    [
                        'type' => 'assistant-versions',
                        'id' => (string) $draftId,
                        'attributes' => $content + ['release_state' => 'draft', 'release_stage' => 'draft'],
                    ],
                ],
            ]);
    }

    public function testCanCreateAssistantWithAiTools(): void
    {
        $category = AssistantCategory::factory()->create(['text' => 'general']);
        $tool = $this->createAiTool();

        $user = User::factory()->create();
        $this->actingAsUser($user);

        $draftId = $this->createAssistant()->draft()->firstOrFail()->getKey();

        $this->jsonApiRaw(
            'patch',
            "/api/hawki/v1/assistant-versions/{$draftId}?include=ai_tools",
            $this->versionPayload($draftId, $this->createPayload(), $this->createRelationships([
                'assistant_category' => $category->id,
                'ai_tools' => [$tool->id],
            ]))
        )
            ->assertOk()
            ->assertJsonPath('data.relationships.ai_tools.data.0.id', (string) $tool->id);

        $this->assertDatabaseHas('assistant_tools', [
            'assistant_version_id' => $draftId,
            'ai_tool_id' => $tool->id,
        ]);
    }

    public function testCanCreateEmptyAssistant(): void
    {
        Event::fake(AssistantCreatedEvent::class);

        $user = User::factory()->create();
        $org = Organization::create(['name' => 'Test Org']);
        $org->users()->attach($user);
        $this->actingAsUser($user);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistants', [
            'data' => ['type' => 'assistants'],
        ])
            ->assertCreated()
            ->assertJson([
                'data' => [
                    'type' => 'assistants',
                    'attributes' => [
                        'handle' => null,
                        'draft_locked' => false,
                        'lock_reason' => null,
                    ],
                ],
            ]);

        $assistant = Assistant::first();
        $draft = $assistant->draft()->first();

        self::assertEquals($user->id, $assistant->creator_id);
        self::assertNotNull($assistant->organization_id);
        self::assertNotNull($draft);
        self::assertNull($draft->category_id);
        self::assertEquals(0, $draft->assistantTags()->count());
        self::assertEquals(0, $draft->ai_tools()->count());
        self::assertEquals(0, $draft->assistantUserPrompts()->count());

        // The seeded draft is exposed with the empty content defaults.
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=draft")
            ->assertOk()
            ->assertJson([
                'data' => [
                    'relationships' => [
                        'draft' => [
                            'data' => ['type' => 'assistant-versions', 'id' => (string) $draft->id],
                        ],
                    ],
                ],
                'included' => [
                    [
                        'type' => 'assistant-versions',
                        'id' => (string) $draft->id,
                        'attributes' => [
                            'name' => '',
                            'system_prompt' => '',
                            'greeting' => '',
                            'description' => '',
                            'detail_description' => '',
                            'allow_remix' => false,
                            'allow_model_select' => false,
                            'release_state' => 'draft',
                            'release_stage' => 'draft',
                            'version' => 0,
                            'model' => '',
                            'max_tokens' => 0,
                            'temp' => 0,
                            'top_p' => 0,
                            'draft_locked' => false,
                        ],
                    ],
                ],
            ]);
    }

    public function testCreateAssistantFailsValidation(): void
    {
        $user = User::factory()->create();
        $this->actingAsUser($user);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistants', $this->identityPayload([
            'handle' => 12345,
        ]))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/handle');

        // Content rules apply where content is written now: the draft row.
        $draftId = $this->createAssistant()->draft()->firstOrFail()->getKey();

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draftId}", $this->versionPayload($draftId, [
            'name' => 12345,
            'temp' => 5.0,
        ]))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/name');
    }

    public function testCreateFailsForDuplicateHandle(): void
    {
        $user = User::factory()->create();
        Assistant::factory()->create(['handle' => 'unique-handle']);

        $this->actingAsUser($user);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistants', $this->identityPayload([
            'handle' => 'unique-handle',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/handle');
    }

    public function testCreateFailsForHandleTakenByAnAiModelLabel(): void
    {
        $user = User::factory()->create();
        $this->createAiModel()->update(['label' => 'taken-handle']);
        $this->actingAsUser($user);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistants', $this->identityPayload([
            'handle' => 'taken-handle',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/handle');

        $this->assertDatabaseMissing('assistants', ['handle' => 'taken-handle']);
    }

    public function testCreateFailsForInvalidHandleFormat(): void
    {
        $user = User::factory()->create();
        $this->actingAsUser($user);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistants', $this->identityPayload([
            'handle' => 'in valid',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/handle');
    }

    public function testCreateFailsForNonexistentAiTool(): void
    {
        $category = AssistantCategory::factory()->create(['text' => 'general']);
        $user = User::factory()->create();
        $this->actingAsUser($user);

        $draftId = $this->createAssistant()->draft()->firstOrFail()->getKey();

        $this->jsonApiRaw(
            'patch',
            "/api/hawki/v1/assistant-versions/{$draftId}",
            $this->versionPayload($draftId, $this->createPayload(), $this->createRelationships([
                'assistant_category' => $category->id,
                'ai_tools' => [999999],
            ]))
        )
            ->assertStatus(404)
            ->assertJsonPath('errors.0.source.pointer', '/data/relationships/ai_tools/data/0');
    }

    public function testCreateRejectsCapabilityTheModelCannotFulfil(): void
    {
        $category = AssistantCategory::factory()->create(['text' => 'general']);
        $user = User::factory()->create();
        $model = $this->createAiModel();
        $this->actingAsUser($user);

        $draftId = $this->createAssistant()->draft()->firstOrFail()->getKey();

        $this->jsonApiRaw(
            'patch',
            "/api/hawki/v1/assistant-versions/{$draftId}",
            $this->versionPayload($draftId, $this->createPayload([
                'model' => $model->getIdentifier(),
                'capabilities' => ['capability:web_search:native'],
            ]), $this->createRelationships([
                'assistant_category' => $category->id,
            ]))
        )
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities')
            ->assertJsonPath('errors.0.detail', 'The selected model cannot fulfil this capability selection.');
    }

    public function testCanCreateAssistantWithoutTags(): void
    {
        $user = User::factory()->create();
        $this->actingAsUser($user);

        $assistant = $this->createAssistant();

        self::assertEquals(0, $assistant->draft()->first()->assistantTags()->count());
    }

    /**
     * Creates an identity through the API as the acting user; content is
     * written afterwards on its draft row.
     */
    private function createAssistant(): Assistant
    {
        $response = $this->jsonApiRaw('post', '/api/hawki/v1/assistants', [
            'data' => ['type' => 'assistants'],
        ])
            ->assertCreated();

        /** @var Assistant $assistant */
        $assistant = Assistant::query()->findOrFail((int) $response->json('data.id'));

        return $assistant;
    }
}
