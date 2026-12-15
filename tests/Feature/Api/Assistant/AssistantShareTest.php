<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantSharedUser;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Events\AssistantCreatedEvent;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Support\ContextualScopeStatics;
use Tests\TestCase;

#[CoversNothing()]
class AssistantShareTest extends TestCase
{
    use RefreshDatabase;

    // --- the assistant's assistant_shares relationship (read-only) ---

    public function testOwnerCanReadSharesViaAssistantRelationship(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $assistant->sharedUsers()->sync([
            $alice->id => ['can_edit' => false],
            $bob->id => ['can_edit' => true],
        ]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}/assistant-shares?filter[role]=viewer&include=user")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'assistant-shares')
            ->assertJsonPath('data.0.attributes.role', 'viewer')
            ->assertJsonPath('data.0.relationships.user.data.id', (string) $alice->id);
    }

    public function testNonOwnerCannotReadSharesViaAssistantRelationship(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'release_stage' => 'organizational']);

        $coCreator = User::factory()->create();
        $assistant->sharedUsers()->sync([$coCreator->id => ['can_edit' => true]]);

        foreach ([$coCreator, User::factory()->create()] as $user) {
            $this->actingAsUser($user);

            $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}/assistant-shares")
                ->assertForbidden();
        }
    }

    /**
     * Shares are written through the assistant-shares resource alone: the
     * assistant's relationship offers no write routes.
     */
    public function testAssistantSharesRelationshipWritesHaveNoRoutes(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $this->actingAsUser($owner);

        $uri = "/api/hawki/v1/assistants/{$assistant->id}/relationships/assistant-shares";
        $payload = ['data' => [['type' => 'assistant-shares', 'id' => '1']]];

        $this->jsonApiRaw('post', $uri, $payload)->assertStatus(405);
        $this->jsonApiRaw('patch', $uri, $payload)->assertStatus(405);
        $this->jsonApiRaw('delete', $uri, $payload)->assertStatus(405);
    }

    // --- visibility: co-creators always, viewers only while shared ---

    public function testCoCreatorCanListAndShowPrivateAssistant(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'release_stage' => 'private']);

        $coCreator = User::factory()->create();
        $assistant->sharedUsers()->sync([$coCreator->id => ['can_edit' => true]]);

        $this->actingAsUser($coCreator);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $assistant->id);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk();

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[shared_with_user]=true')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function testCoCreatorCanShowDraftAssistant(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'release_stage' => 'draft']);

        $coCreator = User::factory()->create();
        $assistant->sharedUsers()->sync([$coCreator->id => ['can_edit' => true]]);

        $this->actingAsUser($coCreator);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk();
    }

    /**
     * Until the shared stage is approved the assistant waits as private,
     * and its viewers must not reach it yet.
     */
    public function testViewerCannotSeePrivateAssistant(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'private',
            'requested_release_stage' => 'shared',
        ]);

        $member = User::factory()->create();
        $assistant->sharedUsers()->sync([$member->id => ['can_edit' => false]]);

        $this->actingAsUser($member);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertForbidden();
    }

    public function testViewerSeesSharedAssistant(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'release_stage' => 'shared']);

        $member = User::factory()->create();
        $assistant->sharedUsers()->sync([$member->id => ['can_edit' => false]]);

        $this->actingAsUser($member);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonPath('data.links.update.meta.message', 'DENIED');

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[shared_with_user]=true')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $assistant->id);
    }

    public function testSharedAssistantIsHiddenFromEveryoneElse(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'release_stage' => 'shared']);
        $assistant->sharedUsers()->sync([User::factory()->create()->id => ['can_edit' => false]]);

        $this->actingAsUser(User::factory()->create());

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertForbidden();
    }

    // --- assistant-shares resource: index + store + update + destroy ---

    public function testCreatorListsSharesFilteredByRole(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $alice = User::factory()->create(['name' => 'Alice']);
        $bob = User::factory()->create();
        $assistant->sharedUsers()->sync([
            $alice->id => ['can_edit' => false],
            $bob->id => ['can_edit' => true],
        ]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-shares?filter[assistant]={$assistant->id}&filter[role]=viewer&include=user")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.role', 'viewer')
            ->assertJsonPath('data.0.relationships.user.data.id', (string) $alice->id)
            ->assertJsonPath('included.0.attributes.display_name', 'Alice')
            ->assertJsonPath('included.0.attributes.username', $alice->username);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-shares?filter[assistant]={$assistant->id}&filter[role]=co_creator&include=user")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.role', 'co_creator')
            ->assertJsonPath('data.0.relationships.user.data.id', (string) $bob->id);
    }

    public function testIndexListsOnlySharesOfOwnAssistants(): void
    {
        $owner = User::factory()->create();
        $mine = Assistant::factory()->create(['creator_id' => $owner->id]);
        $theirs = Assistant::factory()->create(['creator_id' => User::factory()->create()->id]);

        $mine->sharedUsers()->sync([User::factory()->create()->id]);
        // Being a co-creator of someone else's assistant does not reveal its list.
        $theirs->sharedUsers()->sync([$owner->id => ['can_edit' => true], User::factory()->create()->id]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistant-shares')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function testCreatorAddsAViewer(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);
        $alice = User::factory()->create();

        $this->actingAsUser($owner);

        $this->createShare($assistant, $alice, 'viewer')
            ->assertCreated()
            ->assertJsonPath('data.attributes.role', 'viewer');

        $this->assertDatabaseHas('assistant_shared_users', ['assistant_id' => $assistant->id, 'user_id' => $alice->id, 'can_edit' => false]);
    }

    /**
     * The real KnownUsersAccessScope hides users outside one's group chats;
     * sharing must still reach them.
     */
    public function testCreatorSharesWithAUserOutsideTheirGroupChats(): void
    {
        $restoreScopeStatics = ContextualScopeStatics::rebind(User::class);

        try {
            $owner = User::factory()->create();
            $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);
            $stranger = User::factory()->create();

            $this->actingAsUser($owner);

            $this->jsonApiRaw('get', "/api/hawki/v1/users/{$stranger->id}")->assertNotFound();

            $this->createShare($assistant, $stranger, 'viewer')->assertCreated();

            $this->assertDatabaseHas('assistant_shared_users', ['assistant_id' => $assistant->id, 'user_id' => $stranger->id]);
            $this->jsonApiRaw('get', "/api/hawki/v1/users/{$stranger->id}")->assertNotFound();
        } finally {
            $restoreScopeStatics();
        }
    }

    /**
     * (assistant, user) is unique: a second share for the same person is a
     * 422, whichever role it asks for; changing the role is a PATCH.
     */
    public function testCreateRejectsAnAlreadySharedUser(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);
        $alice = User::factory()->create();
        $assistant->sharedUsers()->sync([$alice->id => ['can_edit' => false]]);

        $this->actingAsUser($owner);

        $this->createShare($assistant, $alice, 'viewer')->assertStatus(422);
        $this->createShare($assistant, $alice, 'co_creator')->assertStatus(422);

        self::assertSame(1, $assistant->sharedUsers()->count());
    }

    public function testUpdateChangesTheRole(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);
        $alice = User::factory()->create();
        $assistant->sharedUsers()->sync([$alice->id => ['can_edit' => false]]);
        $share = AssistantSharedUser::query()->where('assistant_id', $assistant->id)->sole();

        $this->actingAsUser($owner);

        $this->updateShare($share, ['role' => 'co_creator'])
            ->assertOk()
            ->assertJsonPath('data.attributes.role', 'co_creator');
        self::assertTrue($share->refresh()->can_edit);

        $this->updateShare($share, ['role' => 'viewer'])->assertOk();
        self::assertFalse($share->refresh()->can_edit);
    }

    public function testUpdateKeepsAssistantAndUser(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);
        $other = Assistant::factory()->create(['creator_id' => $owner->id]);
        $alice = User::factory()->create();
        $assistant->sharedUsers()->sync([$alice->id]);
        $share = AssistantSharedUser::query()->where('assistant_id', $assistant->id)->sole();

        $this->actingAsUser($owner);

        $this->updateShare($share, ['role' => 'viewer'], [
            'assistant' => ['data' => ['type' => 'assistants', 'id' => (string) $other->id]],
            'user' => ['data' => ['type' => 'users', 'id' => (string) $owner->id]],
        ]);

        $share->refresh();
        self::assertSame($assistant->id, $share->assistant_id);
        self::assertSame($alice->id, $share->user_id);
    }

    public function testUpdateRejectsAnUnknownRole(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);
        $assistant->sharedUsers()->sync([User::factory()->create()->id]);
        $share = AssistantSharedUser::query()->where('assistant_id', $assistant->id)->sole();

        $this->actingAsUser($owner);

        $this->updateShare($share, ['role' => 'owner'])->assertStatus(422);
    }

    public function testDeleteRemovesTheShareAndRevokesVisibility(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'release_stage' => 'private']);

        $coCreator = User::factory()->create();
        $assistant->sharedUsers()->sync([$coCreator->id => ['can_edit' => true]]);
        $share = AssistantSharedUser::query()->where('assistant_id', $assistant->id)->sole();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-shares/{$share->id}")->assertNoContent();
        $this->assertDatabaseMissing('assistant_shared_users', ['id' => $share->id]);

        $this->actingAsUser($coCreator);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertForbidden();
    }

    /**
     * Co-creators edit the assistant but never re-distribute it; strangers
     * cannot touch its list either.
     */
    public function testOnlyTheCreatorManagesShares(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'release_stage' => 'organizational']);

        $coCreator = User::factory()->create();
        $assistant->sharedUsers()->sync([$coCreator->id => ['can_edit' => true]]);
        $share = AssistantSharedUser::query()->where('assistant_id', $assistant->id)->sole();

        foreach ([$coCreator, User::factory()->create()] as $user) {
            $this->actingAsUser($user);

            $this->createShare($assistant, User::factory()->create(), 'viewer')->assertForbidden();
            $this->updateShare($share, ['role' => 'viewer'])->assertForbidden();
            $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-shares/{$share->id}")->assertForbidden();
        }

        self::assertTrue($share->refresh()->can_edit);
    }

    public function testCreateRejectsCreatorAsTarget(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $this->actingAsUser($owner);

        $this->createShare($assistant, $owner, 'co_creator')->assertStatus(422);

        $this->assertDatabaseMissing('assistant_shared_users', ['assistant_id' => $assistant->id, 'user_id' => $owner->id]);
    }

    public function testCreateRejectsRemovedUserAsTarget(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $this->actingAsUser($owner);

        $this->createShare($assistant, User::factory()->create(['isRemoved' => true]), 'viewer')->assertStatus(422);
    }

    public function testCreateRejectsAppAccountAsTarget(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $this->actingAsUser($owner);

        $this->createShare($assistant, User::factory()->create(['employeetype' => 'app']), 'viewer')->assertStatus(422);
    }

    public function testCreateRejectsAnUnknownRole(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $this->actingAsUser($owner);

        $this->createShare($assistant, User::factory()->create(), 'owner')->assertStatus(422);
    }

    /**
     * The share list is pivot truth: it must list strangers too. The real
     * KnownUsersAccessScope cannot be armed in the test harness (it needs the
     * booted system-context middleware), so this simulates its effect — a
     * global scope hiding everyone but self and the HAWKI user — and expects
     * the sharee to be included anyway.
     */
    public function testIncludedUserIgnoresUserAccessScopes(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $stranger = User::factory()->create(['name' => 'Stranger']);
        $assistant->sharedUsers()->sync([$stranger->id]);

        // Global scopes cannot be deregistered on a model, so the simulated
        // scope disarms itself in the finally block instead.
        $state = new \ArrayObject(['armed' => true]);
        User::addGlobalScope('test_access', static function (Builder $builder) use ($state): void {
            if (! $state['armed']) {
                return;
            }
            $builder->where(static function (Builder $q): void {
                $q->where('users.id', 1)->orWhere('users.id', PHP_INT_MAX);
            });
        });

        try {
            $this->actingAsUser($owner);

            $this->jsonApiRaw('get', "/api/hawki/v1/assistant-shares?filter[assistant]={$assistant->id}&include=user")
                ->assertOk()
                ->assertJsonPath('data.0.relationships.user.data.id', (string) $stranger->id)
                ->assertJsonPath('included.0.id', (string) $stranger->id)
                ->assertJsonPath('included.0.attributes.display_name', 'Stranger');
        } finally {
            $state['armed'] = false;
        }
    }

    private function createShare(Assistant $assistant, User $user, string $role): TestResponse
    {
        return $this->jsonApiRaw('post', '/api/hawki/v1/assistant-shares', [
            'data' => [
                'type' => 'assistant-shares',
                'attributes' => ['role' => $role],
                'relationships' => [
                    'assistant' => ['data' => ['type' => 'assistants', 'id' => (string) $assistant->id]],
                    'user' => ['data' => ['type' => 'users', 'id' => (string) $user->id]],
                ],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     */
    private function updateShare(AssistantSharedUser $share, array $attributes, array $relationships = []): TestResponse
    {
        return $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-shares/{$share->id}", [
            'data' => array_filter([
                'type' => 'assistant-shares',
                'id' => (string) $share->id,
                'attributes' => $attributes,
                'relationships' => $relationships,
            ]),
        ]);
    }

    // --- shared release ---

    public function testSharedReleaseNeedsViewers(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'release_stage' => 'private']);

        $this->actingAsUser($owner);

        $this->releaseAs($assistant, 'shared')->assertStatus(422);

        self::assertNull($assistant->refresh()->requested_release_stage);
    }

    public function testSharedReleaseWaitsForReviewAsPrivate(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'release_stage' => 'draft']);
        $assistant->sharedUsers()->sync([User::factory()->create()->id => ['can_edit' => false]]);

        $this->actingAsUser($owner);

        $this->releaseAs($assistant, 'shared')->assertOk();

        $assistant->refresh();
        self::assertSame(AssistantReleaseStage::PRIVATE, $assistant->release_stage);
        self::assertSame(AssistantReleaseStage::SHARED, $assistant->requested_release_stage);
        $this->assertDatabaseHas('assistant_reviews', [
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::PENDING->value,
        ]);
    }

    public function testApprovalPromotesToShared(): void
    {
        $assistant = Assistant::factory()->create([
            'release_stage' => 'private',
            'requested_release_stage' => 'shared',
        ]);

        app(AssistantService::class)->promoteRequested($assistant);

        $assistant->refresh();
        self::assertSame(AssistantReleaseStage::SHARED, $assistant->release_stage);
        self::assertNull($assistant->requested_release_stage);
    }

    /**
     * Shared reaches fewer people than the organization: stepping down
     * from organizational needs no fresh review.
     */
    public function testMovingFromOrganizationalToSharedIsFree(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'release_stage' => 'organizational']);
        $assistant->sharedUsers()->sync([User::factory()->create()->id => ['can_edit' => false]]);

        $this->actingAsUser($owner);

        $this->releaseAs($assistant, 'shared')->assertOk();

        self::assertSame(AssistantReleaseStage::SHARED, $assistant->refresh()->release_stage);
    }

    private function releaseAs(Assistant $assistant, string $stage): TestResponse
    {
        return $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", [
            'data' => [
                'type' => 'assistants',
                'id' => (string) $assistant->id,
                'attributes' => ['release_stage' => $stage],
            ],
        ]);
    }

    // --- write-path regressions: shares are written via assistant-shares only ---

    /**
     * The resource update hydrates no shares: an editor may rename, but an
     * `assistant_shares` relationship in the payload must not rewrite the list.
     */
    public function testEditorCannotRewriteSharesViaResourceUpdate(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $editor = User::factory()->create();
        $alice = User::factory()->create();
        $assistant->sharedUsers()->sync([
            $editor->id => ['can_edit' => true],
            $alice->id,
        ]);

        $this->actingAsUser($editor);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", [
            'data' => [
                'type' => 'assistants',
                'id' => (string) $assistant->id,
                'attributes' => ['name' => 'Renamed by sharee'],
                'relationships' => [
                    'assistant_shares' => ['data' => []],
                ],
            ],
        ])->assertSuccessful();

        $this->assertDatabaseHas('assistants', [
            'id' => $assistant->id,
            'name' => 'Renamed by sharee',
        ]);
        self::assertSame(2, $assistant->sharedUsers()->count());
    }

    /**
     * The resource create hydrates no shares: an `assistant_shares`
     * relationship in the payload is either rejected at the document layer
     * or ignored — it never moves another assistant's share.
     */
    public function testCreateRejectsAssistantSharesRelationship(): void
    {
        Event::fake(AssistantCreatedEvent::class);

        $owner = User::factory()->create();
        $org = Organization::create(['name' => 'Test Org']);
        $org->users()->attach($owner);

        $other = Assistant::factory()->create(['creator_id' => $owner->id]);
        $other->sharedUsers()->sync([User::factory()->create()->id]);
        $share = AssistantSharedUser::query()->where('assistant_id', $other->id)->sole();

        $this->actingAsUser($owner);

        $response = $this->jsonApiRaw('post', '/api/hawki/v1/assistants', [
            'data' => [
                'type' => 'assistants',
                'relationships' => [
                    'assistant_shares' => ['data' => [['type' => 'assistant-shares', 'id' => (string) $share->id]]],
                ],
            ],
        ]);

        self::assertContains($response->status(), [201, 400, 404, 422]);

        self::assertSame($other->id, $share->refresh()->assistant_id);
    }

    // --- co-creator policy tier ---

    public function testShareeWithEditGrantCanUpdate(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $editor = User::factory()->create();
        $assistant->sharedUsers()->sync([$editor->id => ['can_edit' => true]]);

        $this->actingAsUser($editor);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", [
            'data' => [
                'type' => 'assistants',
                'id' => (string) $assistant->id,
                'attributes' => ['name' => 'Renamed by sharee'],
            ],
        ])->assertSuccessful();

        $this->assertDatabaseHas('assistants', [
            'id' => $assistant->id,
            'name' => 'Renamed by sharee',
        ]);
    }

    public function testShareeSeesAllowedUpdateLinkOnCollection(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'private',
        ]);

        $editor = User::factory()->create();
        $assistant->sharedUsers()->sync([$editor->id => ['can_edit' => true]]);

        $this->actingAsUser($editor);

        // Exercises the eager-loaded pivot path (AssistantSchema::with()).
        $this->jsonApiRaw('get', '/api/hawki/v1/assistants')
            ->assertOk()
            ->assertJsonPath('data.0.links.update.meta.message', 'ALLOWED');
    }

    public function testShareeWithoutEditGrantCannotUpdate(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $viewer = User::factory()->create();
        $assistant->sharedUsers()->sync([$viewer->id => ['can_edit' => false]]);

        $this->actingAsUser($viewer);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", [
            'data' => [
                'type' => 'assistants',
                'id' => (string) $assistant->id,
                'attributes' => ['name' => 'Nope'],
            ],
        ])->assertForbidden();

        $this->assertDatabaseMissing('assistants', [
            'id' => $assistant->id,
            'name' => 'Nope',
        ]);
    }

    public function testShareeWithEditGrantCannotReleaseOrDelete(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id]);

        $editor = User::factory()->create();
        $assistant->sharedUsers()->sync([$editor->id => ['can_edit' => true]]);

        $this->actingAsUser($editor);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", [
            'data' => ['attributes' => ['release_stage' => 'private']],
        ])->assertForbidden();

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertForbidden();
    }

    // --- user search filter ---

    public function testUserSearchMatchesNameUsernameAndEmail(): void
    {
        User::factory()->create(['name' => 'Ada Lovelace', 'username' => 'ada', 'email' => 'ada@example.com']);
        User::factory()->create(['name' => 'Grace Hopper', 'username' => 'grace', 'email' => 'grace@example.com']);

        $this->actingAsUser(User::factory()->create());

        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=ada')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.username', 'ada');

        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=hopper')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.username', 'grace');

        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=grace@example.com')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.username', 'grace');
    }

    public function testGuestCannotSearchUsers(): void
    {
        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=ada')
            ->assertStatus(401);
    }

    public function testUserSearchExcludesRemovedSystemAndAppAccounts(): void
    {
        $removed = User::factory()->create(['name' => 'Gone Soon', 'isRemoved' => true]);
        $system = User::factory()->create(['name' => 'System Clone', 'employeetype' => 'system']);
        $app = User::factory()->create(['name' => 'Robot One', 'employeetype' => 'app']);

        $this->actingAsUser(User::factory()->create());

        $ids = collect(
            $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=one')
                ->assertOk()
                ->json('data'),
        )->pluck('id')->map(static fn (string $id): int => (int) $id);

        self::assertNotContains($removed->id, $ids);
        self::assertNotContains($system->id, $ids);
        self::assertNotContains($app->id, $ids);
    }

    public function testUserSearchRequiresMinimumLength(): void
    {
        User::factory()->create(['name' => 'Ada Lovelace', 'username' => 'ada']);

        $this->actingAsUser(User::factory()->create());

        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=ad')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=' . urlencode('  ad  '))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function testUserSearchTreatsLikeWildcardsLiterally(): void
    {
        User::factory()->create(['name' => 'Ada Lovelace', 'username' => 'ada']);
        User::factory()->create(['name' => '100% Real', 'username' => 'percent_user']);

        $this->actingAsUser(User::factory()->create());

        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=' . urlencode('%%%'))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=___')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=' . urlencode('0% R'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.username', 'percent_user');

        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=' . urlencode('t_u'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attributes.username', 'percent_user');
    }

    public function testUserSearchIsCappedEvenWithLargePageSize(): void
    {
        User::factory()->count(8)->sequence(
            static fn ($seq): array => ['name' => "Searchable {$seq->index}", 'username' => "searchable{$seq->index}"],
        )->create();

        $this->actingAsUser(User::factory()->create());

        $this->jsonApiRaw('get', '/api/hawki/v1/users?filter[search]=searchable&page[number]=1&page[size]=50')
            ->assertOk()
            ->assertJsonCount(5, 'data');
    }

    // --- is_creator filter ---

    public function testIsCreatorFilterHidesAssistantsSharedWithMe(): void
    {
        $owner = User::factory()->create();
        $mine = Assistant::factory()->create([
            'creator_id' => $owner->id,
            'release_stage' => 'draft',
        ]);

        $other = User::factory()->create();
        $theirs = Assistant::factory()->create([
            'creator_id' => $other->id,
            'release_stage' => 'draft',
        ]);
        $theirs->sharedUsers()->sync([$owner->id]);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[release_stage]=draft&filter[is_creator]=true')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $mine->id);
    }
}
