<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantAvatar;
use App\Models\Assistants\AssistantFeedback;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantTag;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

#[CoversNothing()]
class AssistantIncludeTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    #[DataProvider('includes')]
    public function testIncludeReturnsRelatedResource(string $include, string $type): void
    {
        [$assistant, $owner] = $this->fullySeededAssistant();

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include={$include}")
            ->assertOk();

        $types = collect($response->json('included') ?? [])->pluck('type');

        self::assertContains(
            $type,
            $types->all(),
            "include={$include} did not surface a \"{$type}\" resource",
        );
    }

    /**
     * Content children are reached through the content rows; identity-level
     * relationships stay on the identity.
     */
    public static function includes(): iterable
    {
        yield from [
            'identity category' => ['assistant_category', 'assistant-categories'],
            'release row' => ['release', 'assistant-versions'],
            'draft row' => ['draft', 'assistant-versions'],
            'release avatar' => ['release.assistant_avatar', 'assistant-avatars'],
            'release setting values' => ['release.assistant_setting_values', 'assistant-setting-values'],
            'release starter prompts' => ['release.assistant_user_prompts', 'assistant-user-prompts'],
            'release tools' => ['release.ai_tools', 'ai-tools'],
            'release tags' => ['release.assistant_tags', 'assistant-tags'],
            'release attachments' => ['release.assistant_attachments', 'assistant-attachments'],
            'draft avatar' => ['draft.assistant_avatar', 'assistant-avatars'],
            'reviews' => ['reviews', 'assistant-reviews'],
            'creator' => ['creator', 'users'],
            'remix creator' => ['remix_creator', 'users'],
            'remixed assistant' => ['remixed_assistant', 'assistants'],
            'organization' => ['organization', 'organizations'],
            'feedback' => ['assistant_feedback', 'assistant-feedback'],
            'shared users' => ['shared_users', 'users'],
        ];
    }

    /**
     * @return array{0: Assistant, 1: User}
     */
    private function fullySeededAssistant(): array
    {
        $org = Organization::first();
        $owner = User::factory()->create();
        $remixedFrom = Assistant::factory()->create([
            'creator_id' => User::factory()->create()->id,
            'organization_id' => $org->id,
            'release_stage' => 'organizational',
        ]);

        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
            'organization_id' => $org->id,
            'remixed_assistant_id' => $remixedFrom->id,
            'remixed_creator_id' => $remixedFrom->creator_id,
            'release_stage' => 'organizational',
        ]);

        $setting = AssistantSetting::factory()->create();

        foreach ([$assistant->release()->first(), $assistant->draft()->first()] as $row) {
            $row->settingValues()->create(['setting_id' => $setting->id, 'value' => 'professional']);
            $row->assistantAvatar()->create(['name' => '🎓', 'icon_css' => '']);
            $row->assistantUserPrompts()->create(['text' => 'hello']);
            $row->assistantTags()->attach(AssistantTag::create(['text' => 'sample-' . $row->id])->id);

            // Bare attachment row — no on-disk file is needed for the include test.
            $row->assistantAttachments()->create([
                'uuid' => 'test-include-' . uniqid(),
                'name' => 'knowledge.pdf',
                'type' => 'document',
                'mime' => 'application/pdf',
                'user_id' => $owner->id,
            ]);
        }

        $assistant->release()->first()->ai_tools()->sync([$this->createAiTool()->id]);

        AssistantFeedback::forceCreate([
            'assistant_id' => $assistant->id,
            'user_id' => $owner->id,
            'text' => 'nice',
        ]);
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'status' => 'open',
        ]));
        $assistant->sharedUsers()->sync([User::factory()->create()->id]);

        $assistant->load('release', 'draft');

        return [$assistant, $owner];
    }
}
