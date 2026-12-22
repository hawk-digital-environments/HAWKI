<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantSettingValue;
use App\Models\Assistants\AssistantTag;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

#[CoversNothing()]
class AssistantRemixTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    public function testCanRemixAssistant(): void
    {
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();
        $originalCreator = User::factory()->create();

        $tool = $this->createAiTool();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'remixed_creator_id' => $originalCreator->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        // Children hang off the source's release row — the row a remix clones.
        $release = $assistant->release()->first();
        $release->assistantUserPrompts()->createMany([
            ['text' => 'Prompt one'],
            ['text' => 'Prompt two'],
        ]);
        $release->ai_tools()->attach($tool->id);
        $release->assistantTags()->attach(AssistantTag::create(['text' => 'remix-tag']));
        $release->assistantAvatar()->create(['name' => '🤖', 'icon_css' => '']);
        $release->assistantAttachments()->create([
            'uuid' => 'test-uuid',
            'name' => 'test.png',
            'type' => 'image',
            'mime' => 'image/png',
            'user_id' => $owner->id,
        ]);

        $this->actingAsUser($remixUser);

        $response = $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        $clone = Assistant::where('creator_id', $remixUser->id)->firstOrFail();
        $draft = $clone->draft()->first();

        static::assertEquals($remixUser->id, $clone->creator_id);
        static::assertEquals($owner->id, $clone->remixed_creator_id);
        static::assertNotEquals($assistant->id, $clone->id);
        static::assertEquals($assistant->id, $clone->remixed_assistant_id);
        static::assertNull($clone->handle);

        // The clone is a draft-only identity: the source's release row was
        // cloned into its draft, nothing is released.
        static::assertSame(1, $clone->assistantVersions()->count());
        static::assertNotNull($draft);
        static::assertSame(AssistantReleaseState::DRAFT, $draft->release_state);
        static::assertNull($clone->release()->first());

        static::assertEquals($release->name, $draft->name);
        static::assertEquals($release->system_prompt, $draft->system_prompt);
        static::assertEquals($release->description, $draft->description);
        static::assertEquals($release->greeting, $draft->greeting);
        static::assertEquals($release->allow_remix, $draft->allow_remix);
        static::assertEquals($release->allow_model_select, $draft->allow_model_select);
        static::assertEquals($release->max_tokens, $draft->max_tokens);
        static::assertEquals($release->temp, $draft->temp);
        static::assertEquals($release->top_p, $draft->top_p);
        static::assertEquals($release->model, $draft->model);
        static::assertEquals($release->detail_description, $draft->detail_description);
        static::assertEquals($release->category_id, $draft->category_id);

        static::assertEquals(
            $release->settingValues()->count(),
            $draft->settingValues()->count(),
        );

        foreach ($release->settingValues as $value) {
            static::assertTrue(
                $draft->settingValues()
                    ->where('setting_id', $value->setting_id)
                    ->where('value', $value->value)
                    ->exists(),
            );
        }

        static::assertEquals(2, $draft->assistantUserPrompts()->count());
        static::assertTrue($draft->assistantTags()->where('text', 'remix-tag')->exists());
        static::assertSame('🤖', $draft->assistantAvatar?->name);
        // Knowledge files are intentionally not remixed.
        static::assertEquals(0, $draft->assistantAttachments()->count());

        $response->assertJson([
            'data' => [
                'id' => (string) $clone->id,
                'attributes' => [
                    'is_favorite' => false,
                ],
            ],
        ]);
    }

    public function testItStartsAFreshVersionHistoryOnRemix(): void
    {
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();

        // The source carries its release row, a working draft and a row in
        // the release pipeline, all at a version the clone must not inherit.
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
            'version' => 5,
        ]);
        AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL, [
            'version' => 6,
        ]);
        $sourceRowCount = $assistant->fresh()->assistantVersions()->count();
        static::assertSame(3, $sourceRowCount);

        $this->actingAsUser($remixUser);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        $clone = Assistant::where('creator_id', $remixUser->id)->firstOrFail();

        // The clone's history starts from scratch: a single draft row at
        // version 0, no rows carried over from the source — a remix is a new
        // assistant, not a continuation of the lineage.
        static::assertSame(1, $clone->assistantVersions()->count());
        $draft = $clone->assistantVersions()->first();
        static::assertSame(AssistantReleaseState::DRAFT, $draft->release_state);
        static::assertSame(0, $draft->version);

        // The source's history is untouched.
        static::assertSame($sourceRowCount, $assistant->fresh()->assistantVersions()->count());
    }

    public function testRemixCopiesTheSourceSettingValuesExactlyOnce(): void
    {
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $setting = AssistantSetting::factory()->create();
        $assistant->release()->first()->settingValues()->create(['setting_id' => $setting->getKey(), 'value' => 'formal']);

        $this->actingAsUser($remixUser);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")->assertCreated();

        $draft = Assistant::where('creator_id', $remixUser->id)->firstOrFail()->draft()->first();

        static::assertSame(
            [['setting_id' => $setting->getKey(), 'value' => 'formal']],
            $draft->settingValues()->get()->map(static fn (AssistantSettingValue $value): array => [
                'setting_id' => $value->setting_id,
                'value' => $value->value,
            ])->all(),
        );
    }

    public function testRemixCopiesAiToolsWhenUsersShareOrganization(): void
    {
        $org = Organization::create(['name' => 'Test Org']);
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();
        $org->users()->attach([$owner->id, $remixUser->id]);

        $tool = $this->createAiTool();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $assistant->release()->first()->ai_tools()->attach($tool->id);

        $this->actingAsUser($remixUser);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        $clone = Assistant::where('creator_id', $remixUser->id)->firstOrFail();
        static::assertTrue($clone->draft()->first()->ai_tools()->where('ai_tool_id', $tool->id)->exists());
    }

    public function testRemixDoesNotCopyAiToolsWhenUsersDifferOrgs(): void
    {
        $org1 = Organization::create(['name' => 'Org 1']);
        $org2 = Organization::create(['name' => 'Org 2']);
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();
        $org1->users()->attach($owner->id);
        $org2->users()->attach($remixUser->id);

        $tool = $this->createAiTool();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $assistant->release()->first()->ai_tools()->attach($tool->id);

        $this->actingAsUser($remixUser);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        $clone = Assistant::where('creator_id', $remixUser->id)->firstOrFail();
        static::assertFalse(
            $clone->draft()->first()->ai_tools()->exists(),
            'Tools must only travel with a remix when the remixer shares an organization with the source creator.',
        );
    }

    public function testRemixCopiesCapabilitiesWhenUsersShareOrganization(): void
    {
        $org = Organization::create(['name' => 'Test Org']);
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();
        $org->users()->attach([$owner->id, $remixUser->id]);

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
            'capabilities' => ['capability:web_search:native'],
        ]);

        $this->actingAsUser($remixUser);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        $clone = Assistant::where('creator_id', $remixUser->id)->firstOrFail();
        static::assertSame(['capability:web_search:native'], $clone->draft()->first()->capabilities);
    }

    public function testRemixDoesNotCopyCapabilitiesWhenUsersDifferOrgs(): void
    {
        $org1 = Organization::create(['name' => 'Org 1']);
        $org2 = Organization::create(['name' => 'Org 2']);
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();
        $org1->users()->attach($owner->id);
        $org2->users()->attach($remixUser->id);

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
            'capabilities' => ['capability:web_search:native'],
        ]);

        $this->actingAsUser($remixUser);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        $clone = Assistant::where('creator_id', $remixUser->id)->firstOrFail();
        static::assertNull($clone->draft()->first()->capabilities);
    }

    public function testRemixDoesNotCopyAttachments(): void
    {
        // Knowledge files are intentionally not remixed: each assistant owns
        // its own files (and later its own RAG dataset), so the clone starts
        // with an empty knowledge base.
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $release = $assistant->release()->first();
        $release->assistantAttachments()->createMany([
            [
                'uuid' => 'file-1',
                'name' => 'doc.pdf',
                'type' => 'document',
                'mime' => 'application/pdf',
                'user_id' => $owner->id,
            ],
            [
                'uuid' => 'file-2',
                'name' => 'img.png',
                'type' => 'image',
                'mime' => 'image/png',
                'user_id' => $owner->id,
            ],
        ]);

        $this->actingAsUser($remixUser);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        $clone = Assistant::where('creator_id', $remixUser->id)->firstOrFail();
        static::assertEquals(0, $clone->draft()->first()->assistantAttachments()->count());
        static::assertEquals(2, $release->assistantAttachments()->count());
    }

    public function testRemixDoesNotCopyReviews(): void
    {
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        AssistantReview::forceCreate([
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::APPROVED->value,
            'message' => 'Looks good',
        ]);

        $this->actingAsUser($remixUser);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        $clone = Assistant::where('creator_id', $remixUser->id)->firstOrFail();
        static::assertEquals(0, $clone->reviews()->count());
        static::assertEquals(1, $assistant->fresh()->reviews()->count());
    }

    public function testRemixStartsAsADraftOnlyAssistant(): void
    {
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => 'federated',
        ]);

        $this->actingAsUser($remixUser);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        $clone = Assistant::where('creator_id', $remixUser->id)->firstOrFail();
        static::assertNull($clone->release()->first());
        static::assertSame(AssistantReleaseStage::DRAFT, $clone->draft()->first()->release_stage);
    }

    public function testRemixedCreatorIdIsSourceCreatorId(): void
    {
        $originalCreator = User::factory()->create();
        $owner = User::factory()->create();
        $remixUser = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'remixed_creator_id' => $originalCreator->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);

        $this->actingAsUser($remixUser);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        $clone = Assistant::where('creator_id', $remixUser->id)->firstOrFail();
        static::assertEquals($owner->id, $clone->remixed_creator_id);
    }

    public function testCannotRemixWhenNotAllowed(): void
    {
        $owner = User::factory()->create();
        $remixer = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => false,
        ]);

        $this->actingAsUser($remixer);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertForbidden()
            ->assertJson(['errors' => [['detail' => 'This action is unauthorized.']]]);

        static::assertEquals(1, Assistant::count());
    }

    /**
     * Even with allow_remix = true, a non-owner cannot remix a private/draft
     * assistant: the remix policy requires view permission on the source so
     * that knowing an id is not enough to clone an unpublished assistant.
     */
    public function testCannotRemixPrivateAssistantWhenNotViewer(): void
    {
        $owner = User::factory()->create();
        $remixer = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::PRIVATE->value,
        ]);

        $this->actingAsUser($remixer);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertForbidden();

        static::assertEquals(1, Assistant::count());
    }

    /**
     * `allow_remix` is read from the source's release row: an identity that
     * never released has none, so even its creator cannot remix it.
     */
    public function testCreatorCannotRemixADraftOnlyAssistant(): void
    {
        $owner = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::DRAFT->value,
        ]);
        $initialRowCount = $assistant->assistantVersions()->count();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertForbidden();

        static::assertEquals(1, Assistant::count());
        static::assertSame($initialRowCount, $assistant->fresh()->assistantVersions()->count());
    }

    public function testGuestCannotRemixAssistant(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
        ]);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertStatus(403);
    }

    public function testRemixSkipsVersionOnSourceWhenPrivate(): void
    {
        // Self-remix: the creator can remix their own private assistant (view
        // always passes for the creator), and the source's rows are untouched.
        $owner = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'allow_remix' => true,
            'release_stage' => AssistantReleaseStage::PRIVATE->value,
        ]);
        $initialRowCount = $assistant->assistantVersions()->count();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/remix")
            ->assertCreated();

        static::assertSame($initialRowCount, $assistant->fresh()->assistantVersions()->count());
    }
}
