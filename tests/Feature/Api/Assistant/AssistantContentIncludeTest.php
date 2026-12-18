<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantAttachment;
use App\Models\Assistants\AssistantCategory;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

/**
 * The include paths the frontend's wire mapping depends on: content is read
 * through the content rows, down to a row's settings' own `setting`.
 */
#[CoversNothing()]
class AssistantContentIncludeTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    /** The builder's edit fetch: everything the draft row carries. */
    private const DRAFT_INCLUDES = [
        'draft.assistant_category',
        'draft.assistant_avatar',
        'draft.assistant_tags',
        'draft.assistant_user_prompts',
        'draft.assistant_setting_values.setting',
        'draft.assistant_attachments',
        'draft.ai_tools',
        'release',
        'pending_release',
        'reviews',
    ];

    public function testTheBuilderReadsTheWholeDraftRowThroughOneIdentityRequest(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()
            ->released(AssistantReleaseStage::ORGANIZATIONAL, ['name' => 'Live'])
            ->withDraft(['name' => 'Edited'])
            ->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $category = AssistantCategory::factory()->create(['text' => 'builder-category']);
        $setting = AssistantSetting::factory()->create(['key' => 'language']);
        $draft->update(['category_id' => $category->id]);
        $draft->settingValues()->create(['setting_id' => $setting->id, 'value' => 'de']);
        $draft->assistantUserPrompts()->create(['text' => 'Starter']);
        $draft->assistantAvatar()->create(['name' => '🎓', 'icon_css' => '']);
        AssistantReview::unguarded(fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'status' => 'denied',
            'message' => 'Earlier round',
        ]));

        $this->actingAsUser($owner);

        $data = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['include' => implode(',', self::DRAFT_INCLUDES)]))
            ->assertOk()
            ->json('data.0');

        self::assertSame((string) $draft->id, $data['relationships']['draft']['data']['id']);
        self::assertSame((string) $assistant->release()->value('id'), $data['relationships']['release']['data']['id']);
        self::assertNull($data['relationships']['pending_release']['data']);
        self::assertNotEmpty($data['relationships']['reviews']['data']);

        $included = collect($this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['include' => implode(',', self::DRAFT_INCLUDES)]))->json('included'));
        $row = $included->firstWhere('id', (string) $draft->id);
        self::assertSame('assistant-versions', $row['type']);
        self::assertSame('Edited', $row['attributes']['name']);
        self::assertSame('draft', $row['attributes']['release_state']);
        self::assertFalse($row['attributes']['draft_locked']);
        self::assertSame('builder-category', $included->firstWhere('id', $row['relationships']['assistant_category']['data']['id'])['attributes']['text']);

        $settingValue = $included->firstWhere('type', 'assistant-setting-values');
        self::assertSame('de', $settingValue['attributes']['value']);
        $settingIncluded = $included->firstWhere('type', 'assistant-settings');
        self::assertSame('language', $settingIncluded['attributes']['key']);
    }

    public function testAContentRowIsReadableWithItsOwnNestedIncludes(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $setting = AssistantSetting::factory()->create(['key' => 'formality']);
        $draft->settingValues()->create(['setting_id' => $setting->id, 'value' => 'casual']);
        $draft->assistantUserPrompts()->create(['text' => 'Hello there']);

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$draft->id}?include=assistant_user_prompts,assistant_setting_values.setting,assistant")
            ->assertOk();

        self::assertSame((string) $assistant->id, $response->json('data.relationships.assistant.data.id'));
        $types = collect($response->json('included'))->pluck('type')->all();
        self::assertContains('assistant-user-prompts', $types);
        self::assertContains('assistant-setting-values', $types);
        self::assertContains('assistant-settings', $types);
        self::assertContains('assistants', $types);
    }

    public function testAReviewCarriesItsIdentityLiveRowAndSubmittedRow(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly(['name' => 'Submitted'])->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $review = AssistantReview::unguarded(fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'assistant_version_id' => $draft->id,
            'status' => 'open',
            'requested_release_stage' => 'federated',
        ]));

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistant-reviews/{$review->id}?include=assistant,assistant.release,assistant_version.assistant_user_prompts")
            ->assertOk();

        self::assertSame('open', $response->json('data.attributes.status'));
        self::assertSame('federated', $response->json('data.attributes.requested_release_stage'));
        self::assertSame((string) $draft->id, $response->json('data.relationships.assistant_version.data.id'));
        $included = collect($response->json('included'));
        self::assertSame('Submitted', $included->firstWhere('type', 'assistant-versions')['attributes']['name']);
    }

    /**
     * The store's include set (cards and detail): nothing on the release row
     * it names is privileged, so a plain viewer's request is not narrowed.
     */
    public function testAPlainViewerReadsTheStoreIncludesOfAPublicRelease(): void
    {
        $author = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::FEDERATED)->create(['creator_id' => $author->id]);
        $release = $assistant->release()->first();
        $release->assistantAvatar()->create(['name' => '🎓', 'icon_css' => '']);
        $release->assistantTags()->create(['text' => 'store-tag']);

        $this->actingAsUser(User::factory()->create());

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query([
            'include' => 'creator,assistant_category,release.assistant_avatar,release.assistant_tags,remixed_assistant.release',
            'filter' => ['release_stage' => 'organizational,federated'],
        ]))->assertOk()->assertJsonCount(1, 'data');

        static::assertSame((string) $assistant->id, $response->json('data.0.id'));
        static::assertSame((string) $release->id, $response->json('data.0.relationships.release.data.id'));
        $types = collect($response->json('included'))->pluck('type')->unique()->values()->all();
        self::assertContains('assistant-avatars', $types);
        self::assertContains('assistant-tags', $types);
    }

    /**
     * Mirrors of the include sets the frontend requests outside the builder.
     * Keep in sync with `resources/js/plugins/assistants` —
     * `AssistantHandlesStore.svelte.ts`, `ragIngestion.ts` and
     * `AssistantDetail.svelte`; `tests/js/assistants/includes.test.ts` checks
     * the same lists on the frontend side.
     */

    /** The composer's @-menu: every released assistant, with its starter prompts for the chat welcome hero. */
    public function testTheHandleMenuReadsTheLiveRowWithItsStarterPrompts(): void
    {
        $author = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::FEDERATED)->create(['creator_id' => $author->id]);
        $release = $assistant->release()->first();
        $release->assistantUserPrompts()->create(['text' => 'Starter']);

        $this->actingAsUser(User::factory()->create());

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query([
            'include' => 'creator,assistant_category,release.assistant_avatar,release.assistant_tags,remixed_assistant.release,release.assistant_user_prompts',
            'filter' => ['release_stage' => 'private,organizational,federated'],
            'page' => ['number' => 1, 'size' => 50],
        ]))->assertOk()->assertJsonCount(1, 'data');

        $types = collect($response->json('included'))->pluck('type')->unique()->values()->all();
        self::assertContains('assistant-user-prompts', $types);
    }

    /** The knowledge page's ingestion poll reads the draft row's files; the identity has none of its own. */
    public function testTheKnowledgePagePollsTheDraftRowsFiles(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->released()->withDraft()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        AssistantAttachment::unguarded(static fn () => $draft->assistantAttachments()->create([
            'uuid' => 'file-uuid',
            'name' => 'doc.pdf',
            'type' => 'document',
            'mime' => 'application/pdf',
            'user_id' => $owner->id,
            'rag_status' => 'pending',
        ]));

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=draft.assistant_attachments")->assertOk();

        self::assertSame((string) $draft->id, $response->json('data.relationships.draft.data.id'));
        self::assertSame('pending', collect($response->json('included'))->firstWhere('type', 'assistant-attachments')['attributes']['rag_status']);

        // The identity-level path the poll used before the row split is no relationship of the identity.
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=assistant_attachments")
            ->assertStatus(400)
            ->assertJsonPath('errors.0.detail', 'jsonapi-validation::validation.allowed_include_paths.singular');
    }

    /** The detail page's second, privileged read for the creator. */
    public function testTheCreatorStateReadCarriesTheReviewsAndThePreparedRelease(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=reviews,pending_release")->assertOk();
    }

    /**
     * An unreleased assistant's content lives on its draft row, so the reads
     * behind its cards and detail ("Entwürfe", "Meine Einreichungen", the
     * detail page's privileged read) take it from there — a release-only read
     * leaves them nameless.
     */
    public function testTheListOfUnreleasedAssistantsReadsTheDraftRow(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly(['name' => 'Unreleased name'])->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $draft->assistantAvatar()->create(['name' => '🎓', 'icon_css' => '']);
        $draft->assistantTags()->create(['text' => 'draft-tag']);

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query([
            'include' => 'creator,assistant_category,release.assistant_avatar,release.assistant_tags,remixed_assistant.release,reviews,draft.assistant_category,draft.assistant_avatar,draft.assistant_tags',
            'filter' => ['is_draft_only' => 'true', 'is_creator' => 'true'],
        ]))->assertOk()->assertJsonCount(1, 'data');

        $row = collect($response->json('included'))->firstWhere('type', 'assistant-versions');
        self::assertSame((string) $draft->id, $row['id']);
        self::assertSame('Unreleased name', $row['attributes']['name']);
        $types = collect($response->json('included'))->pluck('type')->unique()->values()->all();
        self::assertContains('assistant-avatars', $types);
        self::assertContains('assistant-tags', $types);
    }

    /** The detail page's privileged read for the owner of an unreleased assistant. */
    public function testTheDetailOfAnUnreleasedAssistantReadsItsDraft(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly(['name' => 'Unreleased name'])->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $draft->assistantUserPrompts()->create(['text' => 'Starter']);

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=draft,draft.assistant_category,draft.assistant_avatar,draft.assistant_tags,draft.assistant_user_prompts,draft.assistant_setting_values.setting,reviews,pending_release")->assertOk();

        self::assertSame((string) $draft->id, $response->json('data.relationships.draft.data.id'));
        self::assertNull($response->json('data.relationships.release.data'));
        self::assertSame('Unreleased name', collect($response->json('included'))->firstWhere('type', 'assistant-versions')['attributes']['name']);
    }

    public function testTheDraftOnlyFilterSeparatesUnreleasedFromReleased(): void
    {
        $owner = User::factory()->create();
        Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        Assistant::factory()->released()->withDraft()->create(['creator_id' => $owner->id]);
        Assistant::factory()->released()->create(['creator_id' => $owner->id]);

        $this->actingAsUser($owner);

        $ids = function (string $value): array {
            return collect($this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['is_draft_only' => $value, 'is_creator' => 'true']]))->json('data'))->pluck('id')->all();
        };

        self::assertCount(1, $ids('true'));
        self::assertCount(2, $ids('false'));
    }
}
