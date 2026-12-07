<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantCategory;
use App\Models\Assistants\AssistantSetting;
use App\Models\Assistants\AssistantSettingValue;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use Database\Seeders\AssistantSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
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

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJson([
                'data' => [
                    'id' => (string) $assistant->id,
                    'type' => 'assistants',
                    'attributes' => [
                        'name' => $assistant->name,
                        'handle' => $assistant->handle,
                        'system_prompt' => $assistant->system_prompt,
                        'greeting' => $assistant->greeting,
                        'description' => $assistant->description,
                        'detail_description' => $assistant->detail_description,
                        'allow_remix' => (int) $assistant->allow_remix,
                        'allow_model_select' => (int) $assistant->allow_model_select,
                        'release_stage' => $assistant->release_stage->value,
                        'model' => $assistant->model,
                        'max_tokens' => $assistant->max_tokens,
                        'temp' => $assistant->temp,
                        'top_p' => $assistant->top_p,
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
    }

    public function testCanShowAssistantWithRelations(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=creator,assistant_user_prompts,ai_tools,assistant_tags")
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
                        'assistant_user_prompts' => [
                            'data' => [],
                        ],
                        'ai_tools' => [
                            'data' => [],
                        ],
                        'assistant_tags' => [
                            'data' => [],
                        ],
                    ],
                ],
            ]);

        $included = collect($response->json('included'));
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

    public function testCanShowAssistantWithVersions(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=assistant_versions")
            ->assertOk();

        $included = collect($response->json('included'));
        $versionResource = $included->first(static fn ($item) => 'assistant-versions' === $item['type']);
        static::assertEquals('', $versionResource['attributes']['text']);
        static::assertEquals('0.0', $versionResource['attributes']['version']);
    }

    public function testCanShowAssistantWithSettingValues(): void
    {
        $this->seed(AssistantSettingSeeder::class);
        $user = User::factory()->create();
        $setting = AssistantSetting::where('key', 'language')->firstOrFail();
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
        ]);
        AssistantSettingValue::forceCreate([
            'assistant_id' => $assistant->id,
            'setting_id' => $setting->id,
            'value' => 'en',
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=assistant_setting_values")
            ->assertOk();

        $included = collect($response->json('included'));
        $valueResource = $included->first(static fn ($item) => 'assistant-setting-values' === $item['type']);
        static::assertEquals('en', $valueResource['attributes']['value']);
    }

    public function testCanShowAssistantWithNestedSettingInclude(): void
    {
        $this->seed(AssistantSettingSeeder::class);
        $user = User::factory()->create();
        $setting = AssistantSetting::where('key', 'language')->firstOrFail();
        $assistant = Assistant::factory()->create([
            'creator_id' => $user->id,
        ]);
        AssistantSettingValue::forceCreate([
            'assistant_id' => $assistant->id,
            'setting_id' => $setting->id,
            'value' => 'en',
        ]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=assistant_setting_values.setting")
            ->assertOk();

        $included = collect($response->json('included'));
        $valueResource = $included->first(static fn ($item) => 'assistant-setting-values' === $item['type']);
        static::assertNotNull($valueResource, 'Setting value resource should be included');
        static::assertSame((string) $setting->id, $valueResource['relationships']['setting']['data']['id']);

        $settingResource = $included->first(static fn ($item) => 'assistant-settings' === $item['type']);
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
            ->assertOk();

        $included = collect($response->json('included'));
        $catResource = $included->first(static fn ($item) => 'assistant-categories' === $item['type']);
        static::assertEquals('general', $catResource['attributes']['text']);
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
        static::assertEquals($original->name, $originalResource['attributes']['name']);
    }

    public function testRelationshipDataAbsentWhenNotIncluded(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonMissingPath('included');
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

        $admin = User::factory()->create();
        $admin->organizations()->attach($orgId, ['role' => 'admin']);
        $member = User::factory()->create();
        $member->organizations()->attach($orgId, ['role' => 'member']);
        $outsider = User::factory()->create();

        // The privileged tier (creator or org admin — `viewCapabilities`,
        // same tier as the ai_tools include) sees the capability selection.
        foreach (['owner' => $owner, 'admin' => $admin] as $viewer) {
            $this->actingAsUser($viewer);
            $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
                ->assertOk()
                ->assertJsonPath('data.attributes.capabilities', ['capability:web_search:native']);
        }

        // Everyone else who can view the assistant gets null instead, and the
        // stored values are untouched.
        foreach ([$member, $outsider] as $viewer) {
            $this->actingAsUser($viewer);
            $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
                ->assertOk()
                ->assertJsonPath('data.attributes.capabilities', null);
        }

        static::assertSame(['capability:web_search:native'], $assistant->fresh()->capabilities);
    }

    public function testToolSelectionDoesNotSurfaceWithoutInclude(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);
        $assistant->ai_tools()->sync([$this->createAiTool()->id]);

        $this->actingAsUser($owner);

        // Relationship members serialize as links-only stubs (the dedicated
        // routes behind them are policy-gated) — the tool identifiers must
        // not surface without the include, which the policy 403-gates for
        // non-privileged viewers.
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.relationships.ai_tools.data');
    }
}
