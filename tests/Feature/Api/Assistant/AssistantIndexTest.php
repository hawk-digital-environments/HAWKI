<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Ai\AiModel;
use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantCategory;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantSettingValue;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\Models\Identifiers\Values\AiModelIdentifier;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ContextualScopeStatics;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

#[CoversNothing()]
class AssistantIndexTest extends TestCase
{
    use RefreshDatabase;

    public function testGuestCannotListAssistants(): void
    {
        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertUnauthorized()
            ->assertJson(['errors' => [['detail' => 'Unauthenticated.']]]);
    }

    public function testCanListAssistants(): void
    {
        $user = User::factory()->create();
        $assistants = Assistant::factory()->count(3)->create(['creator_id' => $user->id, 'allow_remix' => true]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        foreach ($assistants as $i => $assistant) {
            $response
                ->assertJson([
                    'data' => [
                        $i => [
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
                                    'href' => config('app.url') . "/api/hawki/v1/assistants/{$assistant->id}/actions/remix",
                                    'meta' => ['message' => 'ALLOWED'],
                                ],
                            ],
                        ],
                    ],
                ])
                // The identity carries no content: it lives on the content rows.
                ->assertJsonMissingPath("data.{$i}.attributes.name")
                ->assertJsonMissingPath("data.{$i}.attributes.release_stage");
        }

        // Each item's released content is served with its release row.
        $withContent = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?include=release')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $versions = collect($withContent->json('included'))->where('type', 'assistant-versions')->keyBy('id');

        foreach ($assistants as $i => $assistant) {
            $release = $assistant->release()->first();

            $withContent->assertJsonPath("data.{$i}.relationships.release.data.id", (string) $release->id);

            $expected = [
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
            ];

            static::assertEquals($expected, array_intersect_key($versions[(string) $release->id]['attributes'], $expected));
        }
    }

    public function testCanListAssistantsWithRelations(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id]);
        $release = $assistant->release()->first();

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?include=creator,release.assistant_user_prompts')
            ->assertOk()
            ->assertJsonPath('data.0.relationships.creator.data.id', (string) $user->id)
            ->assertJsonPath('data.0.relationships.creator.data.type', 'users')
            ->assertJsonPath('data.0.relationships.release.data.id', (string) $release->id);

        $included = collect($response->json('included'));

        $versionResource = $included->first(static fn ($item) => 'assistant-versions' === $item['type']);
        static::assertSame([], $versionResource['relationships']['assistant_user_prompts']['data']);

        $creatorResource = $included->first(static fn ($item) => 'users' === $item['type']);
        static::assertEquals($user->name, $creatorResource['attributes']['display_name']);
    }

    public function testCanListAssistantsWithContentRows(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create(['creator_id' => $user->id]);
        $draftId = (string) $assistant->draft()->first()->id;
        $releaseId = (string) $assistant->release()->first()->id;

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?include=draft,release')
            ->assertOk()
            ->assertJsonPath('data.0.relationships.draft.data.id', $draftId)
            ->assertJsonPath('data.0.relationships.release.data.id', $releaseId);

        $versions = collect($response->json('included'))->where('type', 'assistant-versions')->keyBy('id');
        static::assertSame(['draft', 'release'], $versions->map(static fn ($item) => $item['attributes']['release_state'])->values()->all());
        static::assertSame(0, $versions[$releaseId]['attributes']['version']);
    }

    public function testItReturnsOnlyOwnSubmittedAssistantsForTheReviewStatusFilter(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $open = Assistant::factory()->create(['creator_id' => $user->id]);
        AssistantReview::forceCreate([
            'assistant_id' => $open->id,
            'status' => AssistantReviewStatus::OPEN->value,
        ]);
        $denied = Assistant::factory()->create(['creator_id' => $user->id]);
        AssistantReview::forceCreate([
            'assistant_id' => $denied->id,
            'status' => AssistantReviewStatus::DENIED->value,
        ]);
        // No review row: never in the list.
        Assistant::factory()->create(['creator_id' => $user->id]);
        // Another user's submission stays out even when visible: the filter is creator-scoped.
        $foreign = Assistant::factory()->create([
            'creator_id' => $other->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        AssistantReview::forceCreate([
            'assistant_id' => $foreign->id,
            'status' => AssistantReviewStatus::OPEN->value,
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[review_status]=open,in_progress,approved,denied,canceled')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        static::assertSame(
            $this->sortedIds([$open, $denied]),
            collect($response->json('data'))->pluck('id')->sort()->values()->all(),
        );
    }

    public function testItMatchesASingleStatusInTheReviewStatusFilter(): void
    {
        $user = User::factory()->create();

        $open = Assistant::factory()->create(['creator_id' => $user->id]);
        AssistantReview::forceCreate([
            'assistant_id' => $open->id,
            'status' => AssistantReviewStatus::OPEN->value,
        ]);
        $approved = Assistant::factory()->create(['creator_id' => $user->id]);
        AssistantReview::forceCreate([
            'assistant_id' => $approved->id,
            'status' => AssistantReviewStatus::APPROVED->value,
        ]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[review_status]=open')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $open->id);
    }

    /** The tab a submission sits on is its newest verdict: history is append-only. */
    public function testTheReviewStatusFilterFollowsTheNewestSubmission(): void
    {
        $user = User::factory()->create();

        // Denied once, then submitted again: an `open` card, no longer a denied one.
        $resubmitted = Assistant::factory()->create(['creator_id' => $user->id]);
        AssistantReview::forceCreate([
            'assistant_id' => $resubmitted->id,
            'status' => AssistantReviewStatus::DENIED->value,
        ]);
        AssistantReview::forceCreate([
            'assistant_id' => $resubmitted->id,
            'status' => AssistantReviewStatus::OPEN->value,
        ]);
        $stillDenied = Assistant::factory()->create(['creator_id' => $user->id]);
        AssistantReview::forceCreate([
            'assistant_id' => $stillDenied->id,
            'status' => AssistantReviewStatus::DENIED->value,
        ]);

        $this->actingAsUser($user);

        $ids = function (string $filter): array {
            return collect(
                $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['review_status' => $filter]]))->json('data')
            )->pluck('id')->all();
        };

        static::assertSame([(string) $resubmitted->id], $ids('open'));
        static::assertSame([(string) $stillDenied->id], $ids('denied'));
    }

    public function testCanFilterAssistantsByCategory(): void
    {
        $user = User::factory()->create();
        $education = AssistantCategory::factory()->create(['text' => 'education']);
        $general = AssistantCategory::factory()->create(['text' => 'general']);
        Assistant::factory()->create(['creator_id' => $user->id, 'category_id' => $education->id]);
        Assistant::factory()->create(['creator_id' => $user->id, 'category_id' => $general->id]);
        Assistant::factory()->create(['creator_id' => $user->id, 'category_id' => $education->id]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[assistant_category][text]=education&include=assistant_category')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $included = collect($response->json('included'));
        $catResources = $included->filter(static fn ($item) => 'assistant-categories' === $item['type']);

        foreach ($catResources as $catResource) {
            static::assertEquals('education', $catResource['attributes']['text']);
        }
    }

    /**
     * The category filter resolves through the release row: a category set on
     * a draft alone does not match, whatever the filter syntax.
     */
    public function testCategoryFilterIgnoresTheDraftRow(): void
    {
        $user = User::factory()->create();
        $education = AssistantCategory::factory()->create(['text' => 'education']);
        $general = AssistantCategory::factory()->create(['text' => 'general']);
        $released = Assistant::factory()->create(['creator_id' => $user->id, 'category_id' => $general->id]);
        Assistant::factory()->create([
            'creator_id' => $user->id,
            'release_stage' => AssistantReleaseStage::DRAFT->value,
            'category_id' => $education->id,
        ]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[assistant_category][text]=education')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[assistant_category][text]=general')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $released->id);
    }

    public function testCanFilterAssistantsByMultipleCategories(): void
    {
        $user = User::factory()->create();
        $education = AssistantCategory::factory()->create(['text' => 'education']);
        $general = AssistantCategory::factory()->create(['text' => 'general']);
        $science = AssistantCategory::factory()->create(['text' => 'science']);
        Assistant::factory()->create(['creator_id' => $user->id, 'category_id' => $education->id]);
        Assistant::factory()->create(['creator_id' => $user->id, 'category_id' => $general->id]);
        Assistant::factory()->create(['creator_id' => $user->id, 'category_id' => $science->id]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[assistant_category][text]=education,general&include=assistant_category')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $included = collect($response->json('included'));
        $catResources = $included->filter(static fn ($item) => 'assistant-categories' === $item['type']);

        foreach ($catResources as $catResource) {
            static::assertContains($catResource['attributes']['text'], ['education', 'general']);
        }
    }

    public function testItReturnsEmptyForACategoryFilterWithoutMatches(): void
    {
        $user = User::factory()->create();
        $general = AssistantCategory::factory()->create(['text' => 'general']);
        Assistant::factory()->create(['creator_id' => $user->id, 'category_id' => $general->id]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[assistant_category][text]=nonexistent')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function testItReturnsAllAssistantsWithoutACategoryFilter(): void
    {
        $user = User::factory()->create();
        Assistant::factory()->count(3)->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function testCanListAssistantsWithOrganization(): void
    {
        $org = Organization::first();

        $user = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
            'organization_id' => $org->id,
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?include=organization')
            ->assertOk();

        $response->assertJson([
            'data' => [
                [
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
            ],
        ]);

        $included = collect($response->json('included'));
        $orgResource = $included->first(static fn ($item) => 'organizations' === $item['type']);
        static::assertEquals($org->name, $orgResource['attributes']['name']);
    }

    public function testCanListAssistantsWithSettingValuesAndCategory(): void
    {
        AssistantSetting::factory()->create(['key' => 'language']);
        $setting = AssistantSetting::where('key', 'language')->firstOrFail();
        $category = AssistantCategory::factory()->create(['text' => 'education']);
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
            'category_id' => $category->id,
        ]);
        $release = $assistant->release()->first();
        $value = AssistantSettingValue::forceCreate([
            'assistant_version_id' => $release->id,
            'setting_id' => $setting->id,
            'value' => 'de',
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?include=release.assistant_setting_values,assistant_category')
            ->assertOk();

        $response->assertJson([
            'data' => [
                [
                    'id' => (string) $assistant->id,
                    'relationships' => [
                        'release' => [
                            'data' => [
                                'id' => (string) $release->id,
                                'type' => 'assistant-versions',
                            ],
                        ],
                        'assistant_category' => [
                            'data' => [
                                'id' => (string) $category->id,
                                'type' => 'assistant-categories',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $included = collect($response->json('included'));

        $versionResource = $included->first(static fn ($item) => 'assistant-versions' === $item['type']);
        static::assertSame(
            [['type' => 'assistant-setting-values', 'id' => (string) $value->id]],
            $versionResource['relationships']['assistant_setting_values']['data'],
        );

        $valueResource = $included->first(static fn ($item) => 'assistant-setting-values' === $item['type']);
        static::assertEquals('de', $valueResource['attributes']['value']);

        $catResource = $included->first(static fn ($item) => 'assistant-categories' === $item['type']);
        static::assertEquals('education', $catResource['attributes']['text']);
    }

    public function testUserCannotSeeOtherUsersPrivateAssistantInList(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'private',
        ]);

        $this->actingAsUser($other);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function testUserCannotSeeOtherUsersDraftAssistantInList(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::DRAFT->value,
        ]);

        $this->actingAsUser($other);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function testUserCanSeeOtherUsersOrganizationalAssistantInList(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);

        $this->actingAsUser($other);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $assistant->id);
    }

    public function testUserCanSeeOwnPrivateAssistantInList(): void
    {
        $user = User::factory()->create();

        Assistant::factory()->create([
            'creator_id' => $user->id,
            'release_stage' => 'private',
        ]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function testOrgAdminSeesEveryAssistantOfTheOrganization(): void
    {
        [$private, $draft] = $this->unreleasedColleagueAssistants();
        $admin = User::factory()->create();
        $admin->organizations()->attach($private->organization_id, ['role' => 'admin']);

        $this->actingAsUser($admin);

        // Drafts and unsubmitted assistants included: admins moderate their organization.
        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        static::assertSame($this->sortedIds([$private, $draft]), collect($response->json('data'))->pluck('id')->sort()->values()->all());
    }

    public function testOrgMembersDoNotSeeColleaguesUnreleasedAssistants(): void
    {
        $this->unreleasedColleagueAssistants();
        $member = User::factory()->create();
        $member->organizations()->attach(Organization::first()->id, ['role' => 'member']);

        $this->actingAsUser($member);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function testPaginationLinksPreserveQueryParams(): void
    {
        $user = User::factory()->create();
        $general = AssistantCategory::factory()->create(['text' => 'general']);
        AssistantCategory::factory()->create(['text' => 'education']);
        Assistant::factory()->count(20)->create([
            'creator_id' => $user->id,
            'category_id' => $general->id,
        ]);

        $this->actingAsUser($user);

        $query = http_build_query([
            'include' => 'release.assistant_tags,assistant_category',
            'fields' => ['assistant-tags' => 'text'],
            'filter' => ['assistant_category' => ['text' => 'general']],
            'page' => ['size' => 5],
        ]);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants?{$query}")
            ->assertOk()
            ->assertJsonStructure([
                'links' => ['first', 'last', 'next'],
            ]);

        $links = $response->json('links');

        static::assertStringContainsString('include=release.assistant_tags%2Cassistant_category', $links['first']);
        static::assertStringContainsString('fields%5Bassistant-tags%5D=text', $links['first']);
        static::assertStringContainsString('filter%5Bassistant_category%5D%5Btext%5D=general', $links['first']);
        static::assertStringContainsString('page%5Bsize%5D=5', $links['first']);
        static::assertStringContainsString('page%5Bnumber%5D=1', $links['first']);
        static::assertStringContainsString('page%5Bnumber%5D=2', $links['next']);
    }

    public function testPaginationAdvancesPagesCorrectly(): void
    {
        $user = User::factory()->create();
        Assistant::factory()->count(2)->create([
            'creator_id' => $user->id,
            'release_stage' => 'federated',
        ]);

        $this->actingAsUser($user);

        $page1Query = http_build_query(['page' => ['size' => 1]]);

        $page1 = $this->jsonApiRaw('get', "/api/hawki/v1/assistants?{$page1Query}")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        static::assertStringContainsString('page%5Bnumber%5D=2', $page1->json('links.next'));
        static::assertNull($page1->json('links.prev'));

        $page2Query = http_build_query(['page' => ['size' => 1, 'number' => 2]]);

        $page2 = $this->jsonApiRaw('get', "/api/hawki/v1/assistants?{$page2Query}")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        static::assertStringContainsString('page%5Bnumber%5D=1', $page2->json('links.prev'));
        static::assertNull($page2->json('links.next'));
    }

    public function testUserCanSeeFederatedAssistantInList(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'federated',
        ]);

        $this->actingAsUser($other);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function testItShowsDeniedActionLinksToNonOwners(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'federated',
            'allow_remix' => false,
        ]);

        $this->actingAsUser($other);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $response->assertJson([
            'data' => [
                [
                    'id' => (string) $assistant->id,
                    'links' => [
                        'remix' => [
                            'href' => config('app.url') . "/api/hawki/v1/assistants/{$assistant->id}/actions/remix",
                            'meta' => ['message' => 'DENIED'],
                        ],
                    ],
                ],
            ],
        ]);
    }

    public function testCanFilterAssistantsByNameCaseInsensitive(): void
    {
        $user = User::factory()->create();
        Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Code Helper']);
        Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Writing Assistant']);
        Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Code Reviewer']);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['name' => 'code']]))
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function testItFiltersByNameCaseInsensitively(): void
    {
        $user = User::factory()->create();
        Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Code Helper']);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['name' => 'CODE']]))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function testItReturnsEmptyForANameFilterWithoutMatches(): void
    {
        $user = User::factory()->create();
        Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Code Helper']);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['name' => 'nonexistent']]))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    /**
     * `name` matches any content row: the released title and the title the
     * draft currently carries both find the assistant.
     */
    public function testNameFilterMatchesAnyContentRow(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $user->id,
            'name' => 'Released Title',
        ]);
        $assistant->draft()->first()->update(['name' => 'Unreleased Working Title']);
        Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Unrelated']);

        $this->actingAsUser($user);

        foreach (['Released Title', 'Unreleased Working Title'] as $needle) {
            $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['name' => $needle]]))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', (string) $assistant->id);
        }
    }

    public function testIsFavoriteAttributeReturnedInList(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id]);
        $user->favoriteAssistants()->attach($assistant->id);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.is_favorite', true);
    }

    public function testIsFavoriteIsFalseWhenNotFavorited(): void
    {
        $user = User::factory()->create();
        Assistant::factory()->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonPath('data.0.attributes.is_favorite', false);
    }

    public function testCanFilterAssistantsByIsFavoriteTrue(): void
    {
        $user = User::factory()->create();
        $favorited = Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Favorited']);
        Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Not Favorited']);
        $user->favoriteAssistants()->attach($favorited->id);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['is_favorite' => 'true']]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $favorited->id);
    }

    public function testCanFilterAssistantsByIsFavoriteFalse(): void
    {
        $user = User::factory()->create();
        $favorited = Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Favorited']);
        Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Not Favorited A']);
        Assistant::factory()->create(['creator_id' => $user->id, 'name' => 'Not Favorited B']);
        $user->favoriteAssistants()->attach($favorited->id);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['is_favorite' => 'false']]))
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function testItCanFilterByAssistantReleaseStatus(): void
    {
        $user = User::factory()->create();
        $organizational = Assistant::factory()->create([
            'creator_id' => $user->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $privateAssistant = Assistant::factory()->create([
            'creator_id' => $user->id,
            'release_stage' => AssistantReleaseStage::PRIVATE->value,
        ]);
        Assistant::factory()->create([
            'creator_id' => $user->id,
            'release_stage' => AssistantReleaseStage::FEDERATED->value,
        ]);

        $this->actingAsUser($user);

        // The stage lives on the release row; a single value ...
        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value]]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $organizational->id);

        // ... and comma-separated values are accepted.
        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value . ',' . AssistantReleaseStage::PRIVATE->value]]))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        static::assertSame(
            $this->sortedIds([$organizational, $privateAssistant]),
            collect($response->json('data'))->pluck('id')->sort()->values()->all(),
        );

        // The array form — repeated query parameters — is accepted as well.
        $arrayForm = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['release_stage' => [AssistantReleaseStage::ORGANIZATIONAL->value, AssistantReleaseStage::PRIVATE->value]]]))
            ->assertOk();

        static::assertSame(
            $this->sortedIds([$organizational, $privateAssistant]),
            collect($arrayForm->json('data'))->pluck('id')->sort()->values()->all(),
        );
    }

    /**
     * `release_stage` resolves through the RELEASE row: an identity that
     * never released has none, so no stage value — not even `draft` — matches it.
     */
    public function testReleaseStageFilterNeverMatchesADraftOnlyAssistant(): void
    {
        $user = User::factory()->create();
        Assistant::factory()->create([
            'creator_id' => $user->id,
            'release_stage' => AssistantReleaseStage::DRAFT->value,
        ]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        foreach (['draft', 'draft,private', 'private,organizational,federated'] as $stages) {
            $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['release_stage' => $stages]]))
                ->assertOk()
                ->assertJsonCount(0, 'data');
        }
    }

    public function testIsFavoriteFilterOnlyScopesToAuthenticatedUser(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $userA->id,
            'release_stage' => 'organizational',
        ]);
        $userA->favoriteAssistants()->attach($assistant->id);

        $this->actingAsUser($userB);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['is_favorite' => 'true']]))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function testCanFilterAssistantsByModelAvailableTrue(): void
    {
        $user = User::factory()->create();
        $offered = Assistant::factory()->create(['creator_id' => $user->id, 'model' => $this->seedOfferedModel('filter-test-offered')]);
        Assistant::factory()->create(['creator_id' => $user->id, 'model' => 'removed-from-catalog-model']);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['model_available' => 'true']]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $offered->id);
    }

    public function testCanFilterAssistantsByModelAvailableFalse(): void
    {
        $user = User::factory()->create();
        Assistant::factory()->create(['creator_id' => $user->id, 'model' => $this->seedOfferedModel('filter-test-offered')]);
        $retired = Assistant::factory()->create(['creator_id' => $user->id, 'model' => 'removed-from-catalog-model']);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['model_available' => 'false']]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $retired->id);
    }

    public function testModelAvailableFilterHonorsContextualScopes(): void
    {
        // AiModel's contextual scopes must be live for this test; outside of
        // it the suite's long-standing unscoped baseline stays untouched.
        $restoreScopeStatics = ContextualScopeStatics::rebind(AiModel::class);

        try {
            $user = User::factory()->create();
            $offered = Assistant::factory()->create(['creator_id' => $user->id, 'model' => $this->seedOfferedModel('filter-test-offered')]);
            Assistant::factory()->create(['creator_id' => $user->id, 'model' => $this->seedOfferedModel('filter-test-no-rule', withUsageRule: false)]);
            Assistant::factory()->create(['creator_id' => $user->id, 'model' => $this->seedOfferedModel('filter-test-inactive-model', activeModel: false)]);
            Assistant::factory()->create(['creator_id' => $user->id, 'model' => $this->seedOfferedModel('filter-test-inactive-provider', activeProvider: false)]);

            $this->actingAsUser($user);

            // "Offered" means exactly what the ai-models list shows: active model,
            // active provider and a usage rule for the current context.
            $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['model_available' => 'true']]))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', (string) $offered->id);

            $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['model_available' => 'false']]))
                ->assertOk()
                ->assertJsonCount(3, 'data');
        } finally {
            $restoreScopeStatics();
        }
    }

    public function testItCanFilterAssistantsBySharedWithUser(): void
    {
        $owner = User::factory()->create();
        $user = User::factory()->create();

        $shared = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::PRIVATE,
        ]);
        $shared->sharedUsers()->sync([$user->id]);

        Assistant::factory()->create([
            'creator_id' => $user->id,
        ]);

        Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::FEDERATED,
        ]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['shared_with_user' => 'true']]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $shared->id);
    }

    public function testItReturnsEmptyForTheSharedWithUserFilterWhenNothingIsShared(): void
    {
        $user = User::factory()->create();

        Assistant::factory()->create(['creator_id' => $user->id]);
        Assistant::factory()->create([
            'creator_id' => User::factory()->create()->id,
            'release_stage' => AssistantReleaseStage::FEDERATED,
        ]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['shared_with_user' => 'true']]))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function testSharedWithUserFilterOnlyScopesToAuthenticatedUser(): void
    {
        $owner = User::factory()->create();
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::PRIVATE,
        ]);
        $assistant->sharedUsers()->sync([$userA->id]);

        $this->actingAsUser($userB);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['shared_with_user' => 'true']]))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function testSharedWithUserFilterFalseIsNoOp(): void
    {
        $owner = User::factory()->create();
        $user = User::factory()->create();

        Assistant::factory()->create([
            'creator_id' => $user->id,
            'release_stage' => AssistantReleaseStage::PRIVATE,
        ]);
        Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::FEDERATED,
        ]);

        $this->actingAsUser($user);

        // `false` bypasses the filter: normal visibility rules apply.
        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?' . http_build_query(['filter' => ['shared_with_user' => 'false']]))
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    /**
     * A sensitive include narrows the collection instead of failing: the
     * assistants the user may only view at the public tier drop out, and a
     * share without the edit grant does not count as privileged.
     */
    #[DataProvider('sensitiveIncludes')]
    public function testSensitiveIncludesNarrowTheCollectionToThePrivilegedTier(string $include): void
    {
        $owner = User::factory()->create();
        $user = User::factory()->create();
        Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => AssistantReleaseStage::FEDERATED,
        ]);
        $own = Assistant::factory()->create(['creator_id' => $user->id]);
        $editShared = Assistant::factory()->create(['creator_id' => $owner->id]);
        $editShared->sharedUsers()->attach($user->id, ['can_edit' => true]);
        $viewShared = Assistant::factory()->create(['creator_id' => $owner->id]);
        $viewShared->sharedUsers()->attach($user->id, ['can_edit' => false]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(4, 'data');

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants?include={$include}")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        static::assertSame(
            $this->sortedIds([$own, $editShared]),
            collect($response->json('data'))->pluck('id')->sort()->values()->all(),
        );
    }

    public static function sensitiveIncludes(): iterable
    {
        yield 'draft' => ['draft'];
        yield 'pending_release' => ['pending_release'];
        yield 'reviews' => ['reviews'];
        yield 'assistant_feedback' => ['assistant_feedback'];
    }

    public function testItReportsTheDraftLockPerAssistantInList(): void
    {
        $user = User::factory()->create();
        $unlocked = Assistant::factory()->withDraft()->create(['creator_id' => $user->id]);
        $reviewPending = Assistant::factory()->withDraft()->create(['creator_id' => $user->id]);
        AssistantReview::forceCreate([
            'assistant_id' => $reviewPending->id,
            'status' => AssistantReviewStatus::OPEN->value,
        ]);
        $inPreparation = Assistant::factory()->withDraft()->create(['creator_id' => $user->id]);
        AssistantFactory::createContentRow($inPreparation, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $byId = collect($response->json('data'))->keyBy('id');

        static::assertSame([false, null], $this->lockOf($byId, $unlocked));
        static::assertSame([true, 'review_pending'], $this->lockOf($byId, $reviewPending));
        static::assertSame([true, 'release_in_preparation'], $this->lockOf($byId, $inPreparation));
    }

    /**
     * Two unreleased assistants of a colleague: a private release and a draft.
     *
     * @return array{0: Assistant, 1: Assistant}
     */
    private function unreleasedColleagueAssistants(): array
    {
        $org = Organization::create(['name' => 'Colleague Org']);
        $colleague = User::factory()->create();
        $colleague->organizations()->attach($org->id, ['role' => 'member']);

        $private = Assistant::factory()->create([
            'creator_id' => $colleague->id,
            'organization_id' => $org->id,
            'release_stage' => AssistantReleaseStage::PRIVATE->value,
        ]);
        $draft = Assistant::factory()->create([
            'creator_id' => $colleague->id,
            'organization_id' => $org->id,
            'release_stage' => AssistantReleaseStage::DRAFT->value,
        ]);

        return [$private, $draft];
    }

    /**
     * @param \Illuminate\Support\Collection<string, array<string, mixed>> $byId
     *
     * @return array{0: bool, 1: null|string}
     */
    private function lockOf($byId, Assistant $assistant): array
    {
        $attributes = $byId[(string) $assistant->id]['attributes'];

        return [$attributes['draft_locked'], $attributes['lock_reason']];
    }

    /**
     * @param list<Assistant> $assistants
     *
     * @return list<string>
     */
    private function sortedIds(array $assistants): array
    {
        return collect($assistants)
            ->map(static fn (Assistant $assistant): string => (string) $assistant->id)
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Inserts a model that counts as offered (active provider, active model,
     * usage rule for the current context) and returns the provider-qualified
     * identifier assistants store (`<provider_id>/<model_id>`). Dropping
     * the usage rule or deactivating the model/provider simulates a model that
     * is no longer offered — exactly what AiModel's contextual scopes hide
     * from the ai-models list. Raw inserts because no AiModel factory exists;
     * mirrors AiToolSeederTest::seedModels (the JSON columns hydrate through
     * their casts).
     */
    private function seedOfferedModel(
        string $modelId,
        bool $withUsageRule = true,
        bool $activeModel = true,
        bool $activeProvider = true,
    ): string {
        $providerId = DB::table('ai_providers')->insertGetId([
            'provider_id' => 'filter-test-' . $modelId,
            'name' => 'Filter Test Provider ' . $modelId,
            'adapter_key' => 'openAi',
            'active' => $activeProvider,
        ]);

        $modelPk = DB::table('ai_models')->insertGetId([
            'provider_id' => $providerId,
            'model_id' => $modelId,
            'label' => 'Filter Test Model ' . $modelId,
            'active' => $activeModel,
            'native_capabilities' => '[]',
            'limits' => '{}',
            'pricing' => '{}',
            'flags' => '[]',
            'settings' => '{}',
        ]);

        if ($withUsageRule) {
            DB::table('ai_model_usage_rules')->insert(['ai_model_id' => $modelPk, 'usage_type' => 'main']);
        }

        return (string) new AiModelIdentifier('filter-test-' . $modelId, $modelId);
    }
}
