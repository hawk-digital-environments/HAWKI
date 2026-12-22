<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantAvatar;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantSettingValue;
use App\Models\Assistants\AssistantUserPrompt;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A content row's children — setting values, starter prompts, the avatar —
 * are writable on an unlocked draft only: a release row, a row in the release
 * pipeline and a locked draft refuse every child write.
 */
#[CoversNothing]
class AssistantChildResourceWriteGuardTest extends TestCase
{
    use RefreshDatabase;

    private const string LOCK_MESSAGE = 'Assistant draft is locked (review_pending) and cannot be modified.';

    private const string NOT_EDITABLE = 'Only draft content rows are editable; row %d is in release_state "%s".';

    private const array OPTIONS = [
        ['value' => '', 'label' => 'Not set'],
        ['value' => 'casual', 'label' => 'Casual'],
        ['value' => 'professional', 'label' => 'Professional'],
    ];

    private string $detail = '';

    private User $owner;

    private AssistantSetting $setting;

    private AssistantSetting $otherSetting;

    /** @var list<array{string, string, array<string, mixed>}> method, URI, document */
    private array $requests = [];

    /** @return iterable<string, array{string, null|string}> the row kind and the release state it must name */
    public static function provideTestItRefusesEveryChildWriteData(): iterable
    {
        yield 'release row' => ['release', 'release'];

        yield 'approved row' => ['approved', 'approved'];

        yield 'locked draft' => ['lockedDraft', null];
    }

    #[DataProvider('provideTestItRefusesEveryChildWriteData')]
    public function testItRefusesEveryChildWrite(string $rowKind, ?string $state): void
    {
        $row = $this->row($rowKind);
        $this->detail = null === $state ? self::LOCK_MESSAGE : \sprintf(self::NOT_EDITABLE, $row->id, $state);
        $this->actingAsUser($this->owner);

        $value = $this->recordSettingValueWrites($row);
        $prompt = $this->recordPromptWrites($row);
        $this->recordAvatarCreate($row);
        $this->sendRecorded();

        $avatar = $row->assistantAvatar()->create(['name' => '🎓', 'icon_css' => '']);
        $this->recordPatch('assistant-avatars', $avatar, ['name' => '☠']);
        $this->recordDelete('assistant-avatars', $avatar);
        $this->sendRecorded();

        static::assertSame('casual', $value->fresh()->value);
        static::assertSame('Hello', $prompt->fresh()->text);
        static::assertSame('🎓', $avatar->fresh()->name);
        static::assertSame(1, $row->settingValues()->count());
        static::assertSame(1, $row->assistantUserPrompts()->count());
        static::assertSame(1, $row->assistantAvatar()->count());
    }

    public function testItStillWritesTheChildrenOfAnUnlockedDraft(): void
    {
        $row = $this->row('draft');
        $this->actingAsUser($this->owner);

        $this->recordSettingValueCreate($row);
        $this->recordPromptCreate($row);
        $this->recordAvatarCreate($row);
        $this->sendRecorded(201);

        static::assertSame(['professional'], $row->settingValues()->pluck('value')->all());
        static::assertSame(['Another one'], $row->assistantUserPrompts()->pluck('text')->all());
        static::assertSame('🧠', $row->assistantAvatar->name);
    }

    private function recordSettingValueCreate(AssistantVersion $row): void
    {
        $this->recordPost('assistant-setting-values', [
            'attributes' => ['value' => 'professional'],
            'relationships' => $this->relationship($row) + [
                'setting' => ['data' => ['type' => 'assistant-settings', 'id' => (string) $this->otherSetting->id]],
            ],
        ]);
    }

    private function recordPromptCreate(AssistantVersion $row): void
    {
        $this->recordPost('assistant-user-prompts', ['attributes' => ['text' => 'Another one'], 'relationships' => $this->relationship($row)]);
    }

    /** Records the value writes of the row — create, update, delete — and returns its existing value. */
    private function recordSettingValueWrites(AssistantVersion $row): AssistantSettingValue
    {
        $value = $row->settingValues()->create(['setting_id' => $this->setting->id, 'value' => 'casual']);

        $this->recordSettingValueCreate($row);
        $this->recordPatch('assistant-setting-values', $value, ['value' => 'professional']);
        $this->recordDelete('assistant-setting-values', $value);

        return $value;
    }

    /** Records the prompt writes of the row — create, delete — and returns its existing prompt. */
    private function recordPromptWrites(AssistantVersion $row): AssistantUserPrompt
    {
        $prompt = $row->assistantUserPrompts()->create(['text' => 'Hello']);

        $this->recordPromptCreate($row);
        $this->recordDelete('assistant-user-prompts', $prompt);

        return $prompt;
    }

    /** Records the creation of the row's avatar; the row has none yet, so the guard is the only thing that can refuse. */
    private function recordAvatarCreate(AssistantVersion $row): void
    {
        $this->recordPost('assistant-avatars', [
            'attributes' => ['name' => '🧠', 'icon_css' => 'background: hsl(45 98% 60%); color: hsl(355 75% 18%)'],
            'relationships' => $this->relationship($row),
        ]);
    }

    /** An assistant with a public release and a draft; the row under test depends on the kind. */
    private function row(string $kind): AssistantVersion
    {
        $this->owner = User::factory()->create();
        $this->setting = AssistantSetting::factory()->create(['key' => 'formality', 'ui_options' => self::OPTIONS]);
        $this->otherSetting = AssistantSetting::factory()->create(['key' => 'language', 'ui_options' => self::OPTIONS]);

        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $this->owner->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $draft = $assistant->draft()->first();

        if ('lockedDraft' === $kind) {
            AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
                'assistant_id' => $assistant->id,
                'assistant_version_id' => $draft->id,
                'status' => AssistantReviewStatus::OPEN,
                'requested_release_stage' => AssistantReleaseStage::ORGANIZATIONAL,
            ]));
        }

        return match ($kind) {
            'release' => $assistant->release()->first(),
            'approved' => AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL),
            default => $draft,
        };
    }

    /** @return array{assistant_version: array{data: array{type: string, id: string}>} */
    private function relationship(AssistantVersion $row): array
    {
        return ['assistant_version' => ['data' => ['type' => 'assistant-versions', 'id' => (string) $row->id]]];
    }

    /** @param array<string, mixed> $resource type, attributes and relationships of the resource to create */
    private function recordPost(string $type, array $resource): void
    {
        $this->requests[] = ['post', "/api/hawki/v1/{$type}", ['data' => ['type' => $type] + $resource]];
    }

    /** @param array<string, mixed> $attributes */
    private function recordPatch(string $type, AssistantSettingValue|AssistantAvatar|AssistantUserPrompt $child, array $attributes): void
    {
        $this->requests[] = ['patch', "/api/hawki/v1/{$type}/{$child->id}", [
            'data' => ['type' => $type, 'id' => (string) $child->id, 'attributes' => $attributes],
        ]];
    }

    private function recordDelete(string $type, AssistantSettingValue|AssistantAvatar|AssistantUserPrompt $child): void
    {
        $this->requests[] = ['delete', "/api/hawki/v1/{$type}/{$child->id}", []];
    }

    /** Sends the recorded requests and asserts the status and detail each must answer. */
    private function sendRecorded(int $status = 422): void
    {
        foreach ($this->requests as [$method, $uri, $document]) {
            $response = $this->jsonApiRaw($method, $uri, $document)->assertStatus($status);

            if (422 === $status) {
                $response->assertJsonPath('errors.0.detail', $this->detail);
            }
        }

        $this->requests = [];
    }
}
