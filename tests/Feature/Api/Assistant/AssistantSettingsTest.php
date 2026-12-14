<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\TestCase;

#[CoversNothing()]
class AssistantSettingsTest extends TestCase
{
    use RefreshDatabase;
    private AssistantSetting $formality;
    private AssistantSetting $language;
    private AssistantSetting $answerLength;

    protected function setUp(): void
    {
        parent::setUp();

        $this->formality = AssistantSetting::factory()->create([
            'key' => 'formality',
            'ui_options' => [
                ['value' => '', 'label' => 'Not set'],
                ['value' => 'casual', 'label' => 'Casual'],
                ['value' => 'balanced', 'label' => 'Balanced'],
                ['value' => 'professional', 'label' => 'Professional'],
                ['value' => 'academic', 'label' => 'Academic'],
            ],
        ]);

        $this->language = AssistantSetting::factory()->create([
            'key' => 'language',
            'ui_options' => [
                ['value' => '', 'label' => 'Not set'],
                ['value' => 'en', 'label' => 'English'],
                ['value' => 'de', 'label' => 'German'],
            ],
        ]);

        $this->answerLength = AssistantSetting::factory()->create([
            'key' => 'answer_style',
            'ui_options' => [
                ['value' => '', 'label' => 'Not set'],
                ['value' => 'concise', 'label' => 'Concise'],
                ['value' => 'balanced', 'label' => 'Balanced'],
                ['value' => 'detailed', 'label' => 'Detailed'],
            ],
        ]);
    }

    public function testOwnerCanCreateSettingValue(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-setting-values', $this->storePayload($this->formality, 'professional', $draft))
            ->assertCreated();

        $this->assertDatabaseHas('assistant_setting_values', [
            'assistant_version_id' => $draft->id,
            'setting_id' => $this->formality->id,
            'value' => json_encode('professional'),
        ]);
    }

    public function testCreateRejectsDuplicateSettingPerAssistant(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $draft->settingValues()->create([
            'setting_id' => $this->formality->id,
            'value' => 'casual',
        ]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-setting-values', $this->storePayload($this->formality, 'professional', $draft))
            ->assertStatus(422);

        self::assertSame(1, $draft->settingValues()->where('setting_id', $this->formality->id)->count());
    }

    public function testCreateRejectsInvalidValue(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('post', '/api/hawki/v1/assistant-setting-values', $this->storePayload($this->formality, 'telepathic', $draft));

        $response->assertStatus(422);
        $response->assertJsonPath('errors.0.source.pointer', '/data/attributes/value');
    }

    public function testOwnerCanUpdateValue(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $value = $draft->settingValues()->create([
            'setting_id' => $this->formality->id,
            'value' => 'casual',
        ]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-setting-values/{$value->id}", [
            'data' => [
                'type' => 'assistant-setting-values',
                'id' => (string) $value->id,
                'attributes' => ['value' => 'professional'],
            ],
        ])->assertOk();

        self::assertSame('professional', $draft->fresh()->settingValues->firstWhere('setting_id', $this->formality->id)->value);
    }

    public function testUpdateRejectsInvalidValue(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $value = $draft->settingValues()->create([
            'setting_id' => $this->formality->id,
            'value' => 'casual',
        ]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-setting-values/{$value->id}", [
            'data' => [
                'type' => 'assistant-setting-values',
                'id' => (string) $value->id,
                'attributes' => ['value' => 'telepathic'],
            ],
        ])->assertStatus(422);
    }

    public function testNonOwnerCannotCreate(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'organizational',
        ]);
        $draft = $assistant->draft()->first();

        $other = User::factory()->create();
        $this->actingAsUser($other);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-setting-values', $this->storePayload($this->formality, 'professional', $draft))
            ->assertForbidden();

        $this->assertDatabaseMissing('assistant_setting_values', ['assistant_version_id' => $draft->id]);
    }

    public function testGuestCannotCreate(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-setting-values', $this->storePayload($this->formality, 'professional', $draft))
            ->assertStatus(401);
    }

    public function testOwnerCanStoreEmptyValueForEmptyTolerantSetting(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-setting-values', $this->storePayload($this->formality, '', $draft))
            ->assertCreated();

        $this->assertDatabaseHas('assistant_setting_values', [
            'assistant_version_id' => $draft->id,
            'setting_id' => $this->formality->id,
            'value' => json_encode(''),
        ]);
    }

    public function testOwnerCanUpdateToEmptyValue(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $value = $draft->settingValues()->create([
            'setting_id' => $this->formality->id,
            'value' => 'casual',
        ]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-setting-values/{$value->id}", [
            'data' => [
                'type' => 'assistant-setting-values',
                'id' => (string) $value->id,
                'attributes' => ['value' => ''],
            ],
        ])->assertOk();

        self::assertSame('', $draft->fresh()->settingValues->firstWhere('setting_id', $this->formality->id)->value);
    }

    public function testEmptyValueRejectedForSettingWithoutEmptyOption(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();

        $setting = AssistantSetting::factory()->create([
            'ui_options' => [
                ['value' => 'only', 'label' => 'Only'],
                ['value' => 'valid', 'label' => 'Valid'],
            ],
        ]);

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('post', '/api/hawki/v1/assistant-setting-values', $this->storePayload($setting, '', $draft));

        $response->assertStatus(422);
        $response->assertJsonPath('errors.0.source.pointer', '/data/attributes/value');
    }

    private function storePayload(AssistantSetting $setting, mixed $value, AssistantVersion $version): array
    {
        return [
            'data' => [
                'type' => 'assistant-setting-values',
                'attributes' => ['value' => $value],
                'relationships' => [
                    'assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $version->id]],
                    'setting' => ['data' => ['type' => 'assistant-settings', 'id' => (string) $setting->id]],
                ],
            ],
        ];
    }
}
