<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantCategory;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantSettingValue;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

#[CoversNothing()]
class AssistantShowTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    public function testCanShowAssistant(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id, 'allow_remix' => true]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJson([
                'data' => [
                    'id' => (string) $assistant->id,
                    'type' => 'assistants',
                    'attributes' => [
                        'handle' => $assistant->handle,
                        'draft_locked' => false,
                        'lock_reason' => null,
                        'is_favorite' => false,
                        'created_at' => $assistant->created_at->toJson(),
                        'updated_at' => $assistant->updated_at->toJson(),
                    ],
                    'links' => [
                        'self' => config('app.url') . "/api/hawki/v1/assistants/{$assistant->id}",
                        'remix' => [
                            'meta' => ['message' => 'ALLOWED'],
                        ],
                    ],
                ],
            ]);

        // Content lives on the content rows; the identity carries none of it.
        foreach (['name', 'system_prompt', 'greeting', 'description', 'detail_description', 'allow_remix', 'allow_model_select', 'release_stage', 'model', 'max_tokens', 'temp', 'top_p', 'capabilities'] as $attribute) {
            $response->assertJsonMissingPath("data.attributes.{$attribute}");
        }

        // The released content is served with the release row.
        $release = $assistant->release()->first();

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=release")
            ->assertOk()
            ->assertJsonPath('data.relationships.release.data.id', (string) $release->id)
            ->assertJson([
                'included' => [
                    [
                        'type' => 'assistant-versions',
                        'id' => (string) $release->id,
                        'attributes' => [
                            'name' => $release->name,
                            'system_prompt' => $release->system_prompt,
                            'greeting' => $release->greeting,
                            'description' => $release->description,
                            'detail_description' => $release->detail_description,
                            'allow_remix' => true,
                            'allow_model_select' => $release->allow_model_select,
                            'release_state' => 'release',
                            'release_stage' => $release->release_stage->value,
                            'model' => $release->model,
                            'max_tokens' => $release->max_tokens,
                            'temp' => $release->temp,
                            'top_p' => $release->top_p,
                        ],
                    ],
                ],
            ]);
    }

    public function testCanShowAssistantWithRelations(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id, 'release_stage' => 'draft']);
        $draftId = (string) $assistant->draft()->first()->id;

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw(
            'get',
            "/api/hawki/v1/assistants/{$assistant->id}?include=creator,draft.assistant_user_prompts,draft.ai_tools,draft.assistant_tags",
        )
            ->assertOk()
            ->assertJson([
                'data' => [
                    'id' => (string) $assistant->id,
                    'type' => 'assistants',
                    'relationships' => [
                        'creator' => [
                            'data' => [
                                'id' => (string) $user->id,
                                'type' => 'users',
                            ],
                        ],
                        'draft' => [
                            'data' => [
                                'id' => $draftId,
                                'type' => 'assistant-versions',
                            ],
                        ],
                    ],
                ],
            ]);

        $included = collect($response->json('included'));

        $versionResource = $included->first(static fn ($item) => 'assistant-versions' === $item['type']);
        static::assertEquals($draftId, $versionResource['id']);
        static::assertSame([], $versionResource['relationships']['assistant_user_prompts']['data']);
        static::assertSame([], $versionResource['relationships']['ai_tools']['data']);
        static::assertSame([], $versionResource['relationships']['assistant_tags']['data']);
        static::assertFalse($versionResource['attributes']['draft_locked']);

        $creatorResource = $included->first(static fn ($item) => 'users' === $item['type']);
        static::assertEquals((string) $user->id, $creatorResource['id']);
        static::assertEquals($user->name, $creatorResource['attributes']['display_name']);
    }

    public function testCanShowAssistantWithOrganization(): void
    {
        $org = Organization::first();

        $user = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
            'organization_id' => $org->id,
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=organization")
            ->assertOk();

        $response->assertJson([
            'data' => [
                'id' => (string) $assistant->id,
                'relationships' => [
                    'organization' => [
                        'data' => [
                            'id' => (string) $org->id,
                            'type' => 'organizations',
                        ],
                    ],
                ],
            ],
        ]);

        $included = collect($response->json('included'));
        $orgResource = $included->first(static fn ($item) => 'organizations' === $item['type']);
        static::assertEquals($org->name, $orgResource['attributes']['name']);
    }

    public function testCanShowAssistantWithContentRowsAndReviews(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $user->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $draftId = (string) $assistant->draft()->first()->id;
        $releaseId = (string) $assistant->release()->first()->id;
        $review = AssistantReview::forceCreate([
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::OPEN->value,
            'requested_release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=draft,release,pending_release,reviews")
            ->assertOk()
            ->assertJson([
                'data' => [
                    'id' => (string) $assistant->id,
                    'relationships' => [
                        'draft' => [
                            'data' => ['type' => 'assistant-versions', 'id' => $draftId],
                        ],
                        'release' => [
                            'data' => ['type' => 'assistant-versions', 'id' => $releaseId],
                        ],
                        'pending_release' => [
                            'data' => null,
                        ],
                        'reviews' => [
                            'data' => [
                                ['type' => 'assistant-reviews', 'id' => (string) $review->id],
                            ],
                        ],
                    ],
                ],
            ]);

        $included = collect($response->json('included'));

        $versions = $included->where('type', 'assistant-versions')->keyBy('id');
        static::assertSame(['draft', 'release'], $versions->map(static fn ($item) => $item['attributes']['release_state'])->values()->all());
        static::assertSame(AssistantReleaseStage::DRAFT->value, $versions[$draftId]['attributes']['release_stage']);
        static::assertSame(AssistantReleaseStage::ORGANIZATIONAL->value, $versions[$releaseId]['attributes']['release_stage']);
        static::assertTrue($versions[$draftId]['attributes']['draft_locked']);

        $reviewResource = $included->first(static fn ($item) => 'assistant-reviews' === $item['type']);
        static::assertEquals((string) $review->id, $reviewResource['id']);
        static::assertSame('open', $reviewResource['attributes']['status']);
        static::assertSame('organizational', $reviewResource['attributes']['requested_release_stage']);
        static::assertNull($reviewResource['attributes']['reviewed_at']);
    }

    public function testCanShowAssistantWithSettingValues(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
        ]);
        $release = $assistant->release()->first();
        $setting = AssistantSetting::factory()->create(['key' => 'language']);
        $value = AssistantSettingValue::forceCreate([
            'assistant_version_id' => $release->id,
            'setting_id' => $setting->id,
            'value' => 'en',
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=release.assistant_setting_values")
            ->assertOk()
            ->assertJsonPath('data.relationships.release.data.id', (string) $release->id);

        $included = collect($response->json('included'));

        $versionResource = $included->first(static fn ($item) => 'assistant-versions' === $item['type']);
        static::assertSame(
            [['type' => 'assistant-setting-values', 'id' => (string) $value->id]],
            $versionResource['relationships']['assistant_setting_values']['data'],
        );

        $valueResource = $included->first(static fn ($item) => 'assistant-setting-values' === $item['type']);
        static::assertEquals('en', $valueResource['attributes']['value']);
    }

    /**
     * The identity document cannot reach `setting` any more (the path runs
     * through the content row and exceeds the include depth), so the nested
     * include is read on the setting value's own document.
     */
    public function testCanShowAssistantSettingValueWithNestedSettingInclude(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
        ]);
        $release = $assistant->release()->first();
        $setting = AssistantSetting::factory()->create(['key' => 'language']);
        $value = AssistantSettingValue::forceCreate([
            'assistant_version_id' => $release->id,
            'setting_id' => $setting->id,
            'value' => 'en',
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistant-setting-values/{$value->id}?include=setting")
            ->assertOk()
            ->assertJsonPath('data.relationships.setting.data.id', (string) $setting->id);

        $settingResource = collect($response->json('included'))->first(static fn ($item) => 'assistant-settings' === $item['type']);
        static::assertNotNull($settingResource, 'Related setting resource should be included via nested include');
        static::assertSame('language', $settingResource['attributes']['key']);
    }

    public function testCanShowAssistantWithCategory(): void
    {
        $user = User::factory()->create();
        $category = AssistantCategory::factory()->create(['text' => 'general']);
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
            'category_id' => $category->id,
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=assistant_category")
            ->assertOk()
            ->assertJsonPath('data.relationships.assistant_category.data.id', (string) $category->id);

        $included = collect($response->json('included'));
        $catResource = $included->first(static fn ($item) => 'assistant-categories' === $item['type']);
        static::assertEquals('general', $catResource['attributes']['text']);
    }

    /**
     * The identity's category is its release row's: an identity that never
     * released has none, whatever its draft says.
     */
    public function testCategoryIsNullForADraftOnlyAssistant(): void
    {
        $user = User::factory()->create();
        $category = AssistantCategory::factory()->create(['text' => 'general']);
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
            'release_stage' => 'draft',
            'category_id' => $category->id,
        ]);
        $draftId = (string) $assistant->draft()->first()->id;

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=assistant_category,draft.assistant_category")
            ->assertOk()
            ->assertJsonPath('data.relationships.assistant_category.data', null)
            ->assertJsonPath('data.relationships.draft.data.id', $draftId);

        $versionResource = collect($response->json('included'))->first(static fn ($item) => 'assistant-versions' === $item['type']);
        static::assertSame(
            ['type' => 'assistant-categories', 'id' => (string) $category->id],
            $versionResource['relationships']['assistant_category']['data'],
        );
    }

    public function testCanShowAssistantWithCreator(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=creator")
            ->assertOk();

        $response->assertJson([
            'data' => [
                'id' => (string) $assistant->id,
                'relationships' => [
                    'creator' => [
                        'data' => [
                            'id' => (string) $user->id,
                            'type' => 'users',
                        ],
                    ],
                ],
            ],
        ]);

        $included = collect($response->json('included'));
        $creatorResource = $included->first(static fn ($item) => 'users' === $item['type']);
        static::assertEquals($user->name, $creatorResource['attributes']['display_name']);
    }

    public function testCanShowAssistantWithRemixedCreator(): void
    {
        $originalCreator = User::factory()->create();
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
            'remixed_creator_id' => $originalCreator->id,
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=remix_creator")
            ->assertOk();

        $response->assertJson([
            'data' => [
                'id' => (string) $assistant->id,
                'relationships' => [
                    'remix_creator' => [
                        'data' => [
                            'id' => (string) $originalCreator->id,
                            'type' => 'users',
                        ],
                    ],
                ],
            ],
        ]);

        $included = collect($response->json('included'));
        $creatorResource = $included->first(static fn ($item) => 'users' === $item['type']);
        static::assertEquals($originalCreator->name, $creatorResource['attributes']['display_name']);
    }

    public function testCanShowAssistantWithRemixedAssistant(): void
    {
        $user = User::factory()->create();
        $original = Assistant::factory()->create(['creator_id' => $user->id]);
        $remix = Assistant::factory()->create([
            'creator_id' => $user->id,
            'remixed_assistant_id' => $original->id,
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$remix->id}?include=remixed_assistant")
            ->assertOk();

        $response->assertJson([
            'data' => [
                'id' => (string) $remix->id,
                'relationships' => [
                    'remixed_assistant' => [
                        'data' => [
                            'id' => (string) $original->id,
                            'type' => 'assistants',
                        ],
                    ],
                ],
            ],
        ]);

        $included = collect($response->json('included'));
        $originalResource = $included->first(static fn ($item) => 'assistants' === $item['type']);
        static::assertEquals((string) $original->id, $originalResource['id']);
        static::assertEquals($original->handle, $originalResource['attributes']['handle']);
    }

    public function testRelationshipDataAbsentWhenNotIncluded(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        // Relationship linkage only appears for included paths.
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonMissingPath('included')
            ->assertJsonMissingPath('data.relationships.release.data')
            ->assertJsonMissingPath('data.relationships.draft.data');
    }

    public function testUserCannotShowOtherUsersPrivateAssistant(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'private',
        ]);

        $this->actingAsUser($other);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertForbidden();
    }

    public function testUserCannotShowOtherUsersDraftAssistant(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'draft',
        ]);

        $this->actingAsUser($other);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertForbidden();
    }

    #[DataProvider('sensitiveIncludes')]
    public function testSensitiveIncludesAreForbiddenForPlainViewers(string $include): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::FEDERATED->value,
        ]);

        $this->actingAsUser($viewer);

        // The assistant itself stays visible; only the sensitive include is refused.
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk();

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include={$include}")
            ->assertForbidden()
            ->assertJson(['errors' => [['detail' => 'This action is unauthorized.']]]);
    }

    public static function sensitiveIncludes(): iterable
    {
        yield 'draft' => ['draft'];
        yield 'pending_release' => ['pending_release'];
        yield 'reviews' => ['reviews'];
        yield 'assistant_feedback' => ['assistant_feedback'];
    }

    public function testPlainViewerMayIncludeTheReleasedContent(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $category = AssistantCategory::factory()->create(['text' => 'general']);
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::FEDERATED->value,
            'category_id' => $category->id,
        ]);
        $releaseId = (string) $assistant->release()->first()->id;

        $this->actingAsUser($viewer);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=release,assistant_category,creator")
            ->assertOk()
            ->assertJsonPath('data.relationships.release.data.id', $releaseId)
            ->assertJsonPath('data.relationships.assistant_category.data.id', (string) $category->id)
            ->assertJsonPath('data.relationships.creator.data.id', (string) $owner->id);
    }

    #[DataProvider('privilegedViewers')]
    public function testSensitiveIncludesAreAllowedForThePrivilegedTier(string $tier): void
    {
        $org = Organization::first();
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
            'organization_id' => $org->id,
            'release_stage' => AssistantReleaseStage::FEDERATED->value,
        ]);
        $draftId = (string) $assistant->draft()->first()->id;
        $review = AssistantReview::forceCreate([
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::OPEN->value,
        ]);

        $viewer = User::factory()->create();
        match ($tier) {
            'edit sharee' => $assistant->sharedUsers()->attach($viewer->id, ['can_edit' => true]),
            'org admin' => $viewer->organizations()->attach($org->id, ['role' => 'admin']),
        };

        $this->actingAsUser($viewer);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=draft,reviews")
            ->assertOk()
            ->assertJsonPath('data.relationships.draft.data.id', $draftId)
            ->assertJsonPath('data.relationships.reviews.data.0.id', (string) $review->id);
    }

    public static function privilegedViewers(): iterable
    {
        yield 'edit sharee' => ['edit sharee'];
        yield 'org admin' => ['org admin'];
    }

    public function testSensitiveIncludesAreForbiddenForAViewOnlySharee(): void
    {
        $owner = User::factory()->create();
        $sharee = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::PRIVATE->value,
        ]);
        $assistant->sharedUsers()->attach($sharee->id, ['can_edit' => false]);

        $this->actingAsUser($sharee);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=release")
            ->assertOk();

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=draft")
            ->assertForbidden();
    }

    public function testItShowsTheDeniedReleaseLinkToNonCreators(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'federated',
            'allow_remix' => true,
        ]);

        $this->actingAsUser($other);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk();

        $response->assertJson([
            'data' => [
                'id' => (string) $assistant->id,
                'links' => [
                    'remix' => [
                        'meta' => ['message' => 'ALLOWED'],
                    ],
                    'release' => [
                        'meta' => ['message' => 'DENIED'],
                    ],
                ],
            ],
        ]);
    }

    public function testItShowsTheDeniedRemixLinkWhenRemixIsNotAllowed(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'federated',
            'allow_remix' => false,
        ]);

        $this->actingAsUser($other);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk();

        $response->assertJson([
            'data' => [
                'id' => (string) $assistant->id,
                'links' => [
                    'remix' => [
                        'meta' => ['message' => 'DENIED'],
                    ],
                ],
            ],
        ]);
    }

    public function testItShowsAllowedFavoriteLinksToTheCreator(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'draft',
        ]);

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk();

        // Favorite actions authorize via view (delegated from addFavorite/removeFavorite
        // policy methods), so the creator must see both as ALLOWED - matching the
        // authorization the controller actually enforces. Both share the same route
        // URI (/favorite), distinguished by HTTP method, so the href must be
        // the real registered route, not derived from the controller method name.
        $response->assertJson([
            'data' => [
                'id' => (string) $assistant->id,
                'links' => [
                    'addFavorite' => [
                        'meta' => ['message' => 'ALLOWED'],
                    ],
                    'removeFavorite' => [
                        'meta' => ['message' => 'ALLOWED'],
                    ],
                ],
            ],
        ]);
    }

    public function testItShowsNoActionLinksWhenUnauthenticated(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
            'release_stage' => 'federated',
        ]);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertStatus(401);
    }

    public function testIsFavoriteAttributeOnShowWhenFavorited(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'organizational',
        ]);
        $owner->favoriteAssistants()->attach($assistant->id);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.is_favorite', true);
    }

    public function testIsFavoriteAttributeOnShowWhenNotFavorited(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'organizational',
        ]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.is_favorite', false);
    }

    public function testItReportsTheReviewPendingDraftLock(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
        ]);
        AssistantReview::forceCreate([
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::OPEN->value,
        ]);
        $draftId = (string) $assistant->draft()->first()->id;
        $releaseId = (string) $assistant->release()->first()->id;

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=draft,release")
            ->assertOk()
            ->assertJsonPath('data.attributes.draft_locked', true)
            ->assertJsonPath('data.attributes.lock_reason', 'review_pending');

        $versions = collect($response->json('included'))->where('type', 'assistant-versions')->keyBy('id');
        static::assertTrue($versions[$draftId]['attributes']['draft_locked']);
        static::assertFalse($versions[$releaseId]['attributes']['draft_locked']);
    }

    public function testItReportsTheReleaseInPreparationDraftLock(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL);
        $approvedId = (string) $assistant->pendingRelease()->first()->id;

        $this->actingAsUser($owner);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=pending_release,draft")
            ->assertOk()
            ->assertJsonPath('data.attributes.draft_locked', true)
            ->assertJsonPath('data.attributes.lock_reason', 'release_in_preparation')
            ->assertJsonPath('data.relationships.pending_release.data.id', $approvedId);
    }

    public function testCapabilitiesVisibleOnlyToThePrivilegedTier(): void
    {
        $orgId = Organization::first()->id;
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'organization_id' => $orgId,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
            'capabilities' => ['capability:web_search:native'],
        ]);
        $release = $assistant->release()->first();

        $admin = User::factory()->create();
        $admin->organizations()->attach($orgId, ['role' => 'admin']);
        $member = User::factory()->create();
        $member->organizations()->attach($orgId, ['role' => 'member']);
        $outsider = User::factory()->create();

        // The capability selection sits on the release row; the privileged tier
        // (creator or org admin — `viewCapabilities`) sees it.
        foreach (['owner' => $owner, 'admin' => $admin] as $viewer) {
            $this->actingAsUser($viewer);
            $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=release")
                ->assertOk()
                ->assertJsonPath('included.0.attributes.capabilities', ['capability:web_search:native']);
        }

        // Everyone else who can view the assistant gets null instead, and the
        // stored values are untouched.
        foreach ([$member, $outsider] as $viewer) {
            $this->actingAsUser($viewer);
            $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=release")
                ->assertOk()
                ->assertJsonPath('included.0.attributes.capabilities', null);
        }

        static::assertSame(['capability:web_search:native'], $release->fresh()->capabilities);
    }

    public function testToolSelectionDoesNotSurfaceWithoutInclude(): void
    {
        $owner = User::factory()->create();
        $outsider = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::FEDERATED->value,
        ]);
        $release = $assistant->release()->first();
        $release->ai_tools()->sync([$this->createAiTool()->id]);

        $this->actingAsUser($owner);

        // The identity has no tool relationship at all, and the content row
        // serialises its relationships as links-only stubs — the tool
        // identifiers do not surface without the include.
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.relationships.ai_tools');

        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$release->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.relationships.ai_tools');

        // The content row behind the include is 403-gated for non-privileged viewers.
        $this->actingAsUser($outsider);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$release->id}?include=ai_tools")
            ->assertForbidden();
    }
}
