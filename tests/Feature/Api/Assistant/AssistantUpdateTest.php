<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Ai\AiModel;
use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantTag;
use App\Models\Assistants\AssistantVersion;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Events\AssistantUpdatedEvent;
use App\Services\Assistant\Exceptions\AssistantHandleLockedException;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

/**
 * Writes split along the identity/content line: the identity takes the
 * handle (writable until release), every content write lands on the draft row.
 */
#[CoversNothing()]
class AssistantUpdateTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
    }

    // --- Identity: the handle, writable until release ---

    public function testTheHandleIsRepeatableWhileTheAssistantDrafts(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id, 'handle' => null]);

        $this->actingAsUser($user);

        // Regression: the update branch must accept handles without a leading "@".
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, [
            'handle' => 'new-handle',
        ]))
            ->assertOk()
            ->assertJsonPath('data.attributes.handle', 'new-handle');

        // Repeatable: a generated handle stays correctable while drafting.
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, [
            'handle' => 'renamed',
        ]))
            ->assertOk()
            ->assertJsonPath('data.attributes.handle', 'renamed');

        $this->assertDatabaseHas('assistants', ['id' => $assistant->id, 'handle' => 'renamed']);
    }

    public function testAnEmptiedHandleIsStoredAsNull(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id, 'handle' => 'stable-handle']);

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, [
            'handle' => null,
        ]))
            ->assertOk()
            ->assertJsonPath('data.attributes.handle', null);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, [
            'handle' => '',
        ]))
            ->assertOk()
            ->assertJsonPath('data.attributes.handle', null);

        // Never an empty string: the unique index would read it as a taken handle.
        $this->assertDatabaseHas('assistants', ['id' => $assistant->id, 'handle' => null]);

        // A second emptied handle is no duplicate, so it stores as null as well.
        $other = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id, 'handle' => 'second-handle']);
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$other->id}", $this->identityDocument($other, [
            'handle' => '',
        ]))
            ->assertOk()
            ->assertJsonPath('data.attributes.handle', null);
    }

    public function testAHandleWriteIsRejectedWhileAReviewIsPending(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id, 'handle' => 'first-handle']);
        $draft = $assistant->draft()->firstOrFail();
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'assistant_version_id' => $draft->id,
            'status' => AssistantReviewStatus::OPEN,
        ]));

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, [
            'handle' => 'renamed',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', 'Assistant handle is locked (review_pending) and cannot be changed.');

        $this->assertDatabaseHas('assistants', ['id' => $assistant->id, 'handle' => 'first-handle']);
    }

    public function testAHandleWriteIsRejectedWhileAReleaseIsInPreparation(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id, 'handle' => 'first-handle']);

        $this->actingAsUser($owner);
        $this->startPrivateRelease($assistant)->assertOk();

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, [
            'handle' => 'renamed',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', 'Assistant handle is locked (release_in_preparation) and cannot be changed.');

        $this->assertDatabaseHas('assistants', ['id' => $assistant->id, 'handle' => 'first-handle']);
    }

    public function testAHandleWriteIsRejectedOnceAReleaseRowExists(): void
    {
        $organization = Organization::create(['name' => 'Handle Org']);
        $admin = User::factory()->create();
        $organization->users()->attach($admin, ['role' => 'admin']);
        $user = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL)->create([
            'creator_id' => $user->id,
            'organization_id' => $organization->id,
            'handle' => 'live-handle',
        ]);

        $this->actingAsUser($user);

        $rejectsRename = function () use ($assistant): void {
            $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, [
                'handle' => 'renamed',
            ]))
                ->assertUnprocessable()
                ->assertJsonPath('errors.0.detail', 'Assistant handle is locked (released) and cannot be changed.');
        };

        $rejectsRename();

        // Whatever the stage: unpublishing does not give the handle back.
        $this->actingAsUser($admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/unpublish", [
            'data' => ['type' => 'assistants', 'id' => (string) $assistant->id, 'attributes' => []],
        ])->assertOk();

        $this->actingAsUser($user);
        $rejectsRename();

        $this->assertDatabaseHas('assistants', ['id' => $assistant->id, 'handle' => 'live-handle']);
    }

    public function testADenialBeforeTheFirstReleaseReturnsTheHandleToWritable(): void
    {
        Queue::fake();

        $organization = Organization::create(['name' => 'Handle Org']);
        $author = User::factory()->create();
        $organization->users()->attach($author);
        $admin = User::factory()->create();
        $organization->users()->attach($admin, ['role' => 'admin']);
        $assistant = Assistant::factory()->draftOnly()->create([
            'creator_id' => $author->id,
            'organization_id' => $organization->id,
            'handle' => 'first-handle',
        ]);

        $this->actingAsUser($author);
        $reviewId = $this->submitForReview($assistant);
        $rename = fn () => $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, ['handle' => 'renamed']));

        $rename()->assertUnprocessable();

        $this->actingAsUser($admin);
        $this->decideReview($reviewId, 'deny');

        $this->actingAsUser($author);
        $rename()
            ->assertOk()
            ->assertJsonPath('data.attributes.handle', 'renamed');
    }

    public function testAnAbortedPrivateReleaseReturnsTheHandleToWritable(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id, 'handle' => 'first-handle']);

        $this->actingAsUser($owner);
        $this->startPrivateRelease($assistant)->assertOk();
        $rename = fn () => $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, ['handle' => 'renamed']));

        $rename()->assertUnprocessable();

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/abort-release")->assertOk();

        $rename()
            ->assertOk()
            ->assertJsonPath('data.attributes.handle', 'renamed');
    }

    public function testTheModelItselfRejectsAHandleChangeOnceReleased(): void
    {
        $assistant = Assistant::factory()->released()->create(['handle' => 'live-handle']);

        $this->expectException(AssistantHandleLockedException::class);

        $assistant->update(['handle' => 'moved']);
    }

    public function testCannotUpdateOthersAssistantIdentity(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $owner->id, 'handle' => null]);

        $this->actingAsUser($other);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, [
            'handle' => 'hijacked',
        ]))
            ->assertForbidden()
            ->assertJson(['errors' => [['detail' => 'This action is unauthorized.']]]);
    }

    public function testUpdateRejectsHandleWithLeadingAt(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id, 'handle' => null]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, [
            'handle' => '@invalid',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/handle');
    }

    public function testUpdateRejectsInvalidHandleFormat(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->create(['creator_id' => $user->id, 'handle' => null]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistants/{$assistant->id}", $this->identityDocument($assistant, [
            'handle' => 'in valid',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/handle');
    }

    // --- Content: the draft row ---

    public function testCanUpdateDraftContent(): void
    {
        Event::fake([AssistantUpdatedEvent::class]);

        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id]);
        $draft = $assistant->draft()->firstOrFail();

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'name' => 'Updated Name',
            'description' => 'Updated description.',
        ]))
            ->assertOk();

        $response->assertJsonPath('data.id', (string) $draft->id);
        $response->assertJsonPath('data.attributes.name', 'Updated Name');
        $response->assertJsonPath('data.attributes.release_state', 'draft');

        $this->assertDatabaseHas('assistant_versions', [
            'id' => $draft->id,
            'name' => 'Updated Name',
            'description' => 'Updated description.',
            'system_prompt' => $draft->getRawOriginal('system_prompt'),
        ]);

        Event::assertDispatched(AssistantUpdatedEvent::class, static fn (AssistantUpdatedEvent $event): bool => $event->version->id === $draft->id
            && ['name', 'description'] === $event->changedKeys);
    }

    public function testCannotUpdateOthersDraft(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->firstOrFail();

        $this->actingAsUser($other);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'name' => 'Hacked',
        ]))
            ->assertForbidden()
            ->assertJson(['errors' => [['detail' => 'This action is unauthorized.']]]);
    }

    public function testEditingTheDraftLeavesTheReleaseRowUntouched(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()
            ->released(AssistantReleaseStage::ORGANIZATIONAL, ['name' => 'Live Name'])
            ->withDraft(['name' => 'Draft Name'])
            ->create(['creator_id' => $user->id]);
        $draft = $assistant->draft()->firstOrFail();
        $releaseId = $assistant->release()->firstOrFail()->id;

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'name' => 'Edited Draft',
        ]))
            ->assertOk();

        $this->assertDatabaseHas('assistant_versions', ['id' => $releaseId, 'name' => 'Live Name', 'release_state' => 'release']);
        $this->assertDatabaseHas('assistant_versions', ['id' => $draft->id, 'name' => 'Edited Draft', 'release_state' => 'draft']);
    }

    public function testReleaseRowRejectsContentWrites(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->create(['creator_id' => $user->id]);
        $release = $assistant->release()->firstOrFail();

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$release->id}", $this->versionPayload($release->id, [
            'name' => 'Edited Live',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', 'Only draft content rows are editable; row ' . $release->id . ' is in release_state "release".');

        $this->assertDatabaseHas('assistant_versions', ['id' => $release->id, 'name' => $assistant->release()->first()->name]);
    }

    public function testLockedDraftRejectsWritesWithTheLockReason(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id]);
        $draft = $assistant->draft()->firstOrFail();
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'assistant_version_id' => $draft->id,
            'status' => AssistantReviewStatus::OPEN,
        ]));

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'name' => 'Nope',
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', 'Assistant draft is locked (review_pending) and cannot be modified.');
    }

    public function testCanUpdateDraftTags(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id]);
        $draft = $assistant->draft()->firstOrFail();
        $tag = AssistantTag::firstOrCreate(['text' => 'updated-tag']);

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}?include=assistant_tags", $this->versionPayload($draft->id, [], [
            'assistant_tags' => $this->toMany('assistant-tags', [$tag->id]),
        ]))
            ->assertOk()
            ->assertJsonPath('data.relationships.assistant_tags.data.0.id', (string) $tag->id);

        $this->assertDatabaseHas('assistant_tag', ['assistant_version_id' => $draft->id, 'tag_id' => $tag->id]);
    }

    public function testEditingTheDraftNeverTouchesReviewRows(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id]);
        $draft = $assistant->draft()->firstOrFail();
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::DENIED,
            'message' => 'Looks good',
        ]));

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'name' => 'Updated Name',
        ]))
            ->assertOk();

        $this->assertDatabaseHas('assistant_reviews', [
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::DENIED,
            'message' => 'Looks good',
        ]);
        self::assertSame(1, AssistantReview::query()->where('assistant_id', $assistant->id)->count());
    }

    // --- Capabilities ---

    public function testUpdateAcceptsCapabilities(): void
    {
        $user = User::factory()->create();
        $model = $this->createAiModel(['web_search']);
        $this->createAiTool(capability: 'web_fetch', model: $model);
        $draft = $this->draftOnModel($user, $model);

        $this->actingAsUser($user);

        $this->updateCapabilities($draft, ['capability:web_search:native', 'capability:web_fetch:auto'])
            ->assertOk()
            ->assertJsonPath('data.attributes.capabilities', ['capability:web_search:native', 'capability:web_fetch:auto']);

        self::assertSame(['capability:web_search:native', 'capability:web_fetch:auto'], $draft->fresh()->capabilities);
    }

    public function testUpdateRejectsNativeCapabilityTheModelDoesNotSupport(): void
    {
        $user = User::factory()->create();
        $draft = $this->draftOnModel($user, $this->createAiModel());

        $this->actingAsUser($user);

        $this->updateCapabilities($draft, ['capability:web_search:native'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities')
            ->assertJsonPath('errors.0.detail', 'The selected model cannot fulfil this capability selection.');
    }

    public function testUpdateRejectsAutoCapabilityNoPathFulfils(): void
    {
        $user = User::factory()->create();
        $draft = $this->draftOnModel($user, $this->createAiModel());

        $this->actingAsUser($user);

        $this->updateCapabilities($draft, ['capability:web_fetch:auto'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities')
            ->assertJsonPath('errors.0.detail', 'The selected model cannot fulfil this capability selection.');
    }

    public function testUpdateRejectsToolNotAssignedToTheModel(): void
    {
        $user = User::factory()->create();
        $draft = $this->draftOnModel($user, $this->createAiModel());
        $tool = $this->createAiTool(capability: 'web_fetch');

        $this->actingAsUser($user);

        $this->updateCapabilities($draft, ["capability:web_fetch:{$tool->name}"])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities')
            ->assertJsonPath('errors.0.detail', 'The selected model cannot fulfil this capability selection.');
    }

    public function testUpdateRejectsToolMappedToAnotherCapability(): void
    {
        $user = User::factory()->create();
        $model = $this->createAiModel();
        $draft = $this->draftOnModel($user, $model);
        $tool = $this->createAiTool(capability: 'web_search', model: $model);

        $this->actingAsUser($user);

        $this->updateCapabilities($draft, ["capability:web_fetch:{$tool->name}"])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities')
            ->assertJsonPath('errors.0.detail', 'The selected model cannot fulfil this capability selection.');
    }

    public function testUpdateRejectsInactiveTool(): void
    {
        $user = User::factory()->create();
        $model = $this->createAiModel();
        $draft = $this->draftOnModel($user, $model);
        $tool = $this->createAiTool(capability: 'web_fetch', model: $model);
        $tool->update(['active' => false]);

        $this->actingAsUser($user);

        $this->updateCapabilities($draft, ["capability:web_fetch:{$tool->name}"])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities')
            ->assertJsonPath('errors.0.detail', 'The selected model cannot fulfil this capability selection.');
    }

    public function testUpdateAcceptsCapabilityThroughAssignedTool(): void
    {
        $user = User::factory()->create();
        $model = $this->createAiModel();
        $draft = $this->draftOnModel($user, $model);
        $tool = $this->createAiTool(capability: 'web_fetch', model: $model);

        $this->actingAsUser($user);

        $this->updateCapabilities($draft, ["capability:web_fetch:{$tool->name}"])
            ->assertOk()
            ->assertJsonPath('data.attributes.capabilities', ["capability:web_fetch:{$tool->name}"]);
    }

    public function testUpdateValidatesCapabilitiesAgainstTheSubmittedModel(): void
    {
        $user = User::factory()->create();
        $draft = $this->draftOnModel($user, $this->createAiModel());
        $supported = $this->createAiModel(['web_search']);

        $this->actingAsUser($user);

        // Rejected against the stored model, accepted against the submitted one.
        $this->updateCapabilities($draft, ['capability:web_search:native'], ['model' => $supported->getIdentifier()])
            ->assertOk()
            ->assertJsonPath('data.attributes.capabilities', ['capability:web_search:native']);
    }

    public function testUpdateLeavesStoredCapabilitiesUnjudgedWhileTheModelStays(): void
    {
        $user = User::factory()->create();
        $model = $this->createAiModel();
        $draft = $this->draftOnModel($user, $model);
        $tool = $this->createAiTool(capability: 'web_fetch', model: $model);
        $draft->update(['capabilities' => ["capability:web_fetch:{$tool->name}"]]);

        // The catalog moved on: the stored selection is no longer fulfilable.
        $tool->update(['active' => false]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'name' => 'Renamed',
        ]))
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'Renamed')
            ->assertJsonPath('data.attributes.capabilities', ["capability:web_fetch:{$tool->name}"]);
    }

    public function testUpdateJudgesOnlyNewCapabilitiesBesideUnfulfillableStoredOnes(): void
    {
        $user = User::factory()->create();
        $model = $this->createAiModel();
        $draft = $this->draftOnModel($user, $model);
        $fetchTool = $this->createAiTool(capability: 'web_fetch', model: $model);
        $searchTool = $this->createAiTool(capability: 'web_search', model: $model);
        $draft->update(['capabilities' => ["capability:web_fetch:{$fetchTool->name}"]]);
        $fetchTool->update(['active' => false]);

        $this->actingAsUser($user);

        // The stale stored entry rides along unjudged; a new valid one passes.
        $this->updateCapabilities($draft, ["capability:web_fetch:{$fetchTool->name}", "capability:web_search:{$searchTool->name}"])
            ->assertOk()
            ->assertJsonPath('data.attributes.capabilities', ["capability:web_fetch:{$fetchTool->name}", "capability:web_search:{$searchTool->name}"]);

        // A new unfulfillable one fails — alone, so the stored one was not judged.
        $this->updateCapabilities($draft, ["capability:web_fetch:{$fetchTool->name}", 'capability:web_search:native'])
            ->assertUnprocessable()
            ->assertJsonCount(1, 'errors')
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities')
            ->assertJsonPath('errors.0.detail', 'The selected model cannot fulfil this capability selection.');
    }

    public function testUpdateJudgesStoredCapabilitiesAgainWhenTheModelChanges(): void
    {
        $user = User::factory()->create();
        $draft = $this->draftOnModel($user, $this->createAiModel(['web_search']));
        $draft->update(['capabilities' => ['capability:web_search:native']]);
        $unsupported = $this->createAiModel();

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'model' => $unsupported->getIdentifier(),
        ]))
            ->assertUnprocessable()
            ->assertJsonCount(1, 'errors')
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities')
            ->assertJsonPath('errors.0.detail', 'The selected model cannot fulfil this capability selection.');
    }

    public function testUpdateSkipsFulfilmentChecksWithoutModel(): void
    {
        $user = User::factory()->create();
        $draft = $this->draftOnModel($user, null);

        $this->actingAsUser($user);

        $this->updateCapabilities($draft, ['capability:web_search:native', 'capability:web_fetch:auto'])
            ->assertOk()
            ->assertJsonPath('data.attributes.capabilities', ['capability:web_search:native', 'capability:web_fetch:auto']);
    }

    public function testUpdateRejectsPlainToolNameInCapabilities(): void
    {
        $user = User::factory()->create();
        $draft = $this->draftOnModel($user, null);

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'capabilities' => ['web_search'],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities');
    }

    public function testUpdateRejectsUnknownCapabilityInCapabilities(): void
    {
        $user = User::factory()->create();
        $draft = $this->draftOnModel($user, null);

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'capabilities' => ['capability:no-such-capability:auto'],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities');
    }

    public function testUpdateRejectsMalformedCapabilityTransferString(): void
    {
        $user = User::factory()->create();
        $draft = $this->draftOnModel($user, null);

        $this->actingAsUser($user);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'capabilities' => ['capability:web_search'],
        ]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/capabilities');
    }

    private function startPrivateRelease(Assistant $assistant): TestResponse
    {
        return $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", [
            'data' => ['type' => 'assistants', 'id' => (string) $assistant->id, 'attributes' => ['release_stage' => 'private']],
        ]);
    }

    private function submitForReview(Assistant $assistant): int
    {
        $response = $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", [
            'data' => ['type' => 'assistants', 'id' => (string) $assistant->id, 'attributes' => ['release_stage' => 'organizational']],
        ])->assertOk();

        return (int) $response->json('meta.review.id');
    }

    private function decideReview(int $reviewId, string $transition): void
    {
        // Deciding needs the review in progress: a reviewer picks it up first.
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$reviewId}/transitions/open")->assertOk();

        if ('deny' === $transition) {
            $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-reviews/{$reviewId}", [
                'data' => ['type' => 'assistant-reviews', 'id' => (string) $reviewId, 'attributes' => ['message' => 'Rework the name.']],
            ])->assertOk();
        }

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$reviewId}/transitions/{$transition}")->assertOk();
    }

    private function identityDocument(Assistant $assistant, array $attributes): array
    {
        return [
            'data' => [
                'type' => 'assistants',
                'id' => (string) $assistant->id,
                'attributes' => $attributes,
            ],
        ];
    }

    private function draftOnModel(User $user, ?AiModel $model): AssistantVersion
    {
        $assistant = Assistant::factory()->draftOnly([
            'model' => $model?->getIdentifier() ?? '',
        ])->create(['creator_id' => $user->id]);

        return $assistant->draft()->firstOrFail();
    }

    private function updateCapabilities(AssistantVersion $draft, array $capabilities, array $attributes = []): TestResponse
    {
        return $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, [
            'capabilities' => $capabilities,
            ...$attributes,
        ]));
    }
}
