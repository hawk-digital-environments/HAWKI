<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantFeedback;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

#[CoversNothing()]
class AssistantPolicyTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    /**
     * Privileged relationships exposed via a related-resource URL: only creator
     * or org admin may read.
     */
    #[DataProvider('privilegedRelatedUrls')]
    public function testPrivilegedRelatedUrlMatrix(string $relation): void
    {
        [$assistant, $users] = $this->stakeholderAssistant();
        $this->seedChildren($assistant);

        $url = "/api/hawki/v1/assistants/{$assistant->id}/{$relation}";

        $this->actingAsUser($users['owner']);
        $this->jsonApiRaw('get', $url)->assertOk();

        $this->actingAsUser($users['admin']);
        $this->jsonApiRaw('get', $url)->assertOk();

        $this->actingAsUser($users['member']);
        $this->jsonApiRaw('get', $url)->assertForbidden();

        $this->actingAsUser($users['shared']);
        $this->jsonApiRaw('get', $url)->assertForbidden();

        $this->actingAsUser($users['public']);
        $this->jsonApiRaw('get', $url)->assertForbidden();
    }

    public static function privilegedRelatedUrls(): iterable
    {
        yield from [
            'draft' => ['draft'],
            'pending release' => ['pending-release'],
            'reviews' => ['reviews'],
            'feedback' => ['assistant-feedback'],
        ];
    }

    /**
     * Sensitive include paths on assistants are subject to the privileged policy.
     */
    #[DataProvider('privilegedIncludes')]
    public function testPrivilegedIncludeMatrix(string $include, string $type): void
    {
        [$assistant, $users] = $this->stakeholderAssistant();
        $this->seedChildren($assistant);

        $url = "/api/hawki/v1/assistants/{$assistant->id}?include={$include}";

        $this->actingAsUser($users['owner']);
        $ownerResp = $this->jsonApiRaw('get', $url)->assertOk();
        self::assertNotEmpty(collect($ownerResp->json('included') ?? [])->where('type', $type));

        $this->actingAsUser($users['admin']);
        $adminResp = $this->jsonApiRaw('get', $url)->assertOk();
        self::assertNotEmpty(collect($adminResp->json('included') ?? [])->where('type', $type));

        foreach (['member', 'shared', 'public'] as $role) {
            $this->actingAsUser($users[$role]);
            $this->jsonApiRaw('get', $url)->assertForbidden();
        }
    }

    public static function privilegedIncludes(): iterable
    {
        yield from [
            'feedback' => ['assistant_feedback', 'assistant-feedback'],
            'reviews' => ['reviews', 'assistant-reviews'],
            'draft' => ['draft', 'assistant-versions'],
            'pending release' => ['pending_release', 'assistant-versions'],
        ];
    }

    public function testTagsVisibleToAllViewers(): void
    {
        [$assistant, $users] = $this->stakeholderAssistant();
        $this->seedChildren($assistant);

        $url = "/api/hawki/v1/assistants/{$assistant->id}?include=release.assistant_tags";

        foreach ($users as $user) {
            $this->actingAsUser($user);
            $response = $this->jsonApiRaw('get', $url)->assertOk();
            self::assertNotEmpty(collect($response->json('included') ?? [])->where('type', 'assistant-tags'));
        }
    }

    public function testUserPromptsVisibleToAllViewers(): void
    {
        [$assistant, $users] = $this->stakeholderAssistant();
        $this->seedChildren($assistant);

        $url = "/api/hawki/v1/assistants/{$assistant->id}?include=release.assistant_user_prompts";

        foreach ($users as $user) {
            $this->actingAsUser($user);
            $response = $this->jsonApiRaw('get', $url)->assertOk();
            self::assertNotEmpty(collect($response->json('included') ?? [])->where('type', 'assistant-user-prompts'));
        }
    }

    /**
     * Editing ai_tools on a draft requires the privileged tier
     * (creator, edit-granted sharee, or org admin); plain shared users and other viewers are excluded.
     */
    #[DataProvider('aiToolsEditRoles')]
    public function testAiToolsAttachRequiresPrivileged(string $role, int $expected): void
    {
        [$assistant, $users] = $this->stakeholderAssistant();
        $draft = $assistant->draft()->first();
        $tool = $this->createAiTool();

        $this->actingAsUser($users[$role]);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [], [
            'ai_tools' => $this->toMany('ai-tools', [$tool->id]),
        ]))->assertStatus($expected);
    }

    public static function aiToolsEditRoles(): iterable
    {
        yield from [
            'owner' => ['owner', 200],
            'admin' => ['admin', 200],
            'member' => ['member', 403],
            'shared' => ['shared', 403],
            'public' => ['public', 403],
        ];
    }

    #[DataProvider('privilegedIncludes')]
    public function testIndexSensitiveIncludeNarrowsToPrivilegedAssistants(string $include, string $type): void
    {
        $org = Organization::first();
        $owner = User::factory()->create();
        $owned = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
            'organization_id' => $org->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $this->seedChildren($owned);

        $other = Assistant::factory()->withDraft()->create([
            'creator_id' => User::factory()->create()->id,
            'organization_id' => $org->id,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $this->seedChildren($other);

        // Without the sensitive include, the owner sees both public assistants.
        $this->actingAsUser($owner);
        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')->assertOk()->assertJsonCount(2, 'data');

        // With the sensitive include, the collection narrows to assistants the
        // owner is privileged for (their own), excluding the other public one,
        // and the included section surfaces the requested relationship type.
        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants?include={$include}")->assertOk();
        $ids = collect($response->json('data'))->pluck('id');
        self::assertContains((string) $owned->id, $ids);
        self::assertNotContains((string) $other->id, $ids);
        self::assertNotEmpty(
            collect($response->json('included') ?? [])->where('type', $type),
            "include={$include} did not surface a \"{$type}\" resource for the privileged owner",
        );

        // A public viewer is privileged for none, so they see an empty set.
        $public = User::factory()->create();
        $this->actingAsUser($public);
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants?include={$include}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function testPrivilegedRelationBlockedWhenAssistantHasNoOrganization(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'organization_id' => null,
            'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);
        $this->seedChildren($assistant);

        // An admin of some other organization is NOT privileged when the
        // assistant itself has no organization.
        $admin = User::factory()->create();
        $admin->organizations()->attach(Organization::first()->id, ['role' => 'admin']);

        $this->actingAsUser($admin);
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}/reviews")
            ->assertForbidden();

        $this->actingAsUser($owner);
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}/reviews")
            ->assertOk();
    }

    public function testOnlyAuthorMayUpdateOrDeleteFeedback(): void
    {
        [$assistant, $users] = $this->stakeholderAssistant();
        $assistant->sharedUsers()->sync([$users['shared']->id => ['can_edit' => true]]);

        $feedback = AssistantFeedback::forceCreate([
            'assistant_id' => $assistant->id,
            'user_id' => $users['member']->id,
            'text' => 'nice',
        ]);

        foreach (['update', 'delete'] as $ability) {
            self::assertTrue($users['member']->can($ability, $feedback), "author {$ability}");
            self::assertFalse($users['owner']->can($ability, $feedback), "creator {$ability}");
            self::assertFalse($users['shared']->can($ability, $feedback), "editor {$ability}");
            self::assertFalse($users['admin']->can($ability, $feedback), "org admin {$ability}");
        }
    }

    /**
     * Build an organizational (public-stage) assistant with a full set of
     * stakeholders: owner (creator), org admin, org member, shared user, and
     * an unrelated public viewer. Every stakeholder can `view` the assistant
     * itself (it is public), so relationship access is governed purely by the
     * per-relationship policy methods.
     */
    private function stakeholderAssistant(string $stage = AssistantReleaseStage::ORGANIZATIONAL->value, ?int $orgId = null): array
    {
        $orgId ??= Organization::first()->id;

        $owner = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create([
            'creator_id' => $owner->id,
            'organization_id' => $orgId,
            'release_stage' => $stage,
        ]);

        $admin = User::factory()->create();
        $admin->organizations()->attach($assistant->organization_id, ['role' => 'admin']);

        $member = User::factory()->create();
        $member->organizations()->attach($assistant->organization_id, ['role' => 'member']);

        $shared = User::factory()->create();
        $assistant->sharedUsers()->sync([$shared->id]);

        $public = User::factory()->create();

        return [
            $assistant,
            ['owner' => $owner, 'admin' => $admin, 'member' => $member, 'shared' => $shared, 'public' => $public],
        ];
    }

    private function seedChildren(Assistant $assistant): void
    {
        $release = $assistant->release()->first();
        $setting = AssistantSetting::factory()->create();

        AssistantSettingValue::forceCreate([
            'assistant_version_id' => $release->id,
            'setting_id' => $setting->id,
            'value' => ['formality' => 'professional'],
        ]);

        $release->assistantTags()->attach(AssistantTag::firstOrCreate(['text' => 'sample']));
        AssistantFeedback::forceCreate(['assistant_id' => $assistant->id, 'user_id' => $assistant->creator_id, 'text' => 'nice']);
        AssistantReview::forceCreate(['assistant_id' => $assistant->id, 'status' => AssistantReviewStatus::OPEN->value]);
        AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL);
        $release->assistantUserPrompts()->create(['text' => 'hello']);
        $release->ai_tools()->sync([$this->createAiTool()->id]);
        $release->assistantAttachments()->create([
            'uuid' => 'policy-' . uniqid(),
            'name' => 'knowledge.pdf',
            'type' => 'document',
            'mime' => 'application/pdf',
            'user_id' => $assistant->creator_id,
        ]);
    }
}
