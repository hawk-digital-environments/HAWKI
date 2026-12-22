<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

/**
 * End-to-end "create + attach" workflow for assistant-owned children.
 *
 * These resources are created via their standalone endpoints with the parent
 * supplied in relationships.assistant (JSON:API create-with-relationship).
 * The workflow verifies that a created child is actually linked to the parent,
 * readable through the parent's relationship, and that versioning side-effects
 * fire across the lifecycle.
 */
#[CoversNothing()]
class AssistantOwnedChildrenWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function testCreateUserPromptAttachesToAssistant(): void
    {
        [$owner, $assistant, $draft] = $this->ownerAndDraft();
        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-user-prompts', [
            'data' => [
                'type' => 'assistant-user-prompts',
                'attributes' => ['text' => 'Hello'],
                'relationships' => [
                    'assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $draft->id]],
                ],
            ],
        ])->assertCreated();

        // The created prompt is linked and readable through the version relationship.
        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$draft->id}?include=assistant_user_prompts")
            ->assertOk()
            ->assertJsonCount(1, 'included');

        $this->assertDatabaseHas('assistant_user_prompts', [
            'assistant_version_id' => $draft->id,
            'text' => 'Hello',
        ]);
    }

    public function testCreateFeedbackAttachesToAssistant(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-feedback', [
            'data' => [
                'type' => 'assistant-feedback',
                'attributes' => ['text' => 'Nice'],
                'relationships' => [
                    'assistant' => ['data' => ['type' => 'assistants', 'id' => (string) $assistant->id]],
                ],
            ],
        ])->assertCreated();

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=assistant_feedback")
            ->assertOk()
            ->assertJsonCount(1, 'included');

        // Author is the authenticated caller, not a client-supplied value.
        $this->assertDatabaseHas('assistant_feedback', [
            'assistant_id' => $assistant->id,
            'user_id' => $owner->id,
            'text' => 'Nice',
        ]);
    }

    public function testCreateSettingValueAttachesToAssistant(): void
    {
        [$owner, $assistant, $draft] = $this->ownerAndDraft();
        $setting = $this->assistantSetting();
        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-setting-values', [
            'data' => [
                'type' => 'assistant-setting-values',
                'attributes' => ['value' => 'professional'],
                'relationships' => [
                    'assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $draft->id]],
                    'setting' => ['data' => ['type' => 'assistant-settings', 'id' => (string) $setting->id]],
                ],
            ],
        ])->assertCreated();

        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$draft->id}?include=assistant_setting_values")
            ->assertOk()
            ->assertJsonCount(1, 'included');

        $this->assertDatabaseHas('assistant_setting_values', [
            'assistant_version_id' => $draft->id,
            'setting_id' => $setting->id,
        ]);
    }

    public function testNonOwnerCannotAttachOwnedChildren(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $draft = $assistant->draft()->first();
        $setting = $this->assistantSetting();

        $other = User::factory()->create();
        $this->actingAsUser($other);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-user-prompts', $this->childPayload('assistant-user-prompts', $draft, ['text' => 'x']))
            ->assertForbidden();

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-setting-values', [
            'data' => [
                'type' => 'assistant-setting-values',
                'attributes' => ['value' => 'professional'],
                'relationships' => [
                    'assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $draft->id]],
                    'setting' => ['data' => ['type' => 'assistant-settings', 'id' => (string) $setting->id]],
                ],
            ],
        ])->assertForbidden();

        self::assertSame(0, $draft->assistantUserPrompts()->count());
        self::assertSame(0, $draft->settingValues()->count());
    }

    private function assistantSetting(): AssistantSetting
    {
        return AssistantSetting::factory()->create([
            'key' => 'formality',
            'ui_options' => [
                ['value' => 'casual', 'label' => 'Casual'],
                ['value' => 'balanced', 'label' => 'Balanced'],
                ['value' => 'professional', 'label' => 'Professional'],
            ],
        ]);
    }

    private function childPayload(string $type, AssistantVersion $version, array $attributes): array
    {
        return [
            'data' => [
                'type' => $type,
                'attributes' => $attributes,
                'relationships' => [
                    'assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $version->id]],
                ],
            ],
        ];
    }

    /**
     * @return array{0: User, 1: Assistant, 2: AssistantVersion}
     */
    private function ownerAndDraft(array $assistantOverrides = []): array
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(array_merge(
            ['creator_id' => $owner->id],
            $assistantOverrides,
        ));

        return [$owner, $assistant, $assistant->draft()->first()];
    }
}
