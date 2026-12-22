<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantUserPrompt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

#[CoversNothing()]
class AssistantUserPromptsTest extends TestCase
{
    use RefreshDatabase;

    public function testOwnerCanCreateUserPrompt(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('post', '/api/hawki/v1/assistant-user-prompts', [
            'data' => [
                'type' => 'assistant-user-prompts',
                'attributes' => ['text' => 'First prompt'],
                'relationships' => [
                    'assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $draft->id]],
                ],
            ],
        ])->assertCreated();

        $response->assertJsonPath('data.attributes.text', 'First prompt');
        self::assertNotNull($response->json('data.id'));

        $this->assertDatabaseHas('assistant_user_prompts', [
            'assistant_version_id' => $draft->id,
            'text' => 'First prompt',
        ]);
    }

    public function testOwnerCanDeleteUserPrompt(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $prompt = $draft->assistantUserPrompts()->create(['text' => 'Delete me']);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-user-prompts/{$prompt->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('assistant_user_prompts', [
            'id' => $prompt->id,
        ]);
    }

    public function testNonOwnerCannotDelete(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $prompt = $draft->assistantUserPrompts()->create(['text' => 'Keep me']);

        $other = User::factory()->create();
        $this->actingAsUser($other);

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-user-prompts/{$prompt->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('assistant_user_prompts', ['id' => $prompt->id]);
    }

    public function testNonOwnerCannotCreate(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $other = User::factory()->create();
        $this->actingAsUser($other);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-user-prompts', [
            'data' => [
                'type' => 'assistant-user-prompts',
                'attributes' => ['text' => 'Nope'],
                'relationships' => [
                    'assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $draft->id]],
                ],
            ],
        ])->assertForbidden();

        self::assertSame(0, AssistantUserPrompt::where('assistant_version_id', $draft->id)->count());
    }

    public function testGuestCannotCreate(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-user-prompts', [
            'data' => [
                'type' => 'assistant-user-prompts',
                'attributes' => ['text' => 'Nope'],
                'relationships' => [
                    'assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $draft->id]],
                ],
            ],
        ])->assertStatus(401);
    }

    public function testCreateRequiresText(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-user-prompts', [
            'data' => [
                'type' => 'assistant-user-prompts',
                'attributes' => (object) [],
                'relationships' => [
                    'assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $draft->id]],
                ],
            ],
        ])->assertStatus(422);
    }

    public function testCreateWithoutAssistantLinkageIsForbidden(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-user-prompts', [
            'data' => [
                'type' => 'assistant-user-prompts',
                'attributes' => ['text' => 'No parent'],
            ],
        ])->assertStatus(403);

        $this->assertDatabaseMissing('assistant_user_prompts', ['assistant_version_id' => $draft->id]);
    }

    public function testCreateRequiresCorrectType(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-user-prompts', [
            'data' => [
                'type' => 'assistants',
                'attributes' => ['text' => 'Wrong type'],
                'relationships' => [
                    'assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $draft->id]],
                ],
            ],
        ])->assertStatus(409);
    }
}
