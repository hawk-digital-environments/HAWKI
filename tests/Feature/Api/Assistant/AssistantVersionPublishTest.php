<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantVersion;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Events\AssistantReleasePublishedEvent;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\AssistantKnowledge\Jobs\MonitorAssistantReleaseIngestion;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

/**
 * The regression behind the whole feature: a released assistant stays live
 * and unchanged while its draft is edited, reviewed, and prepared — the
 * release row only moves at the swap, once ingestion is confirmed.
 */
#[CoversNothing()]
class AssistantVersionPublishTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    private User $author;

    private User $admin;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        $organization = Organization::first() ?? Organization::create(['name' => 'Publish Org']);
        $this->author = User::factory()->create();
        $organization->users()->attach($this->author);
        $this->admin = User::factory()->create();
        $organization->users()->attach($this->admin, ['role' => 'admin']);
        $this->stranger = User::factory()->create();
    }

    public function testTheLiveReleaseNeverMovesUntilTheSwap(): void
    {
        Queue::fake();
        Event::fake([AssistantReleasePublishedEvent::class]);

        $assistant = $this->releasedWithDraft('V1', 'V2');
        $live = $assistant->release()->first();
        $liveId = $live->id;
        $draft = $assistant->draft()->first();

        // 1. Editing the draft.
        $this->actingAsUser($this->author);
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, ['system_prompt' => 'v2 prompt']))->assertOk();
        $this->assertLiveUnchanged($assistant, $liveId, 'V1');

        // 2. A public submission is under review.
        $reviewId = $this->submit($assistant, 'organizational');
        $this->assertLiveUnchanged($assistant, $liveId, 'V1');
        $this->assertVisibleInTheStoreAs($assistant, 'V1');

        // 3. A denial costs the live release nothing and frees the draft.
        $this->decide($reviewId, 'deny', 'Please rework the prompt.');
        $this->assertLiveUnchanged($assistant, $liveId, 'V1');
        $this->assertVisibleInTheStoreAs($assistant, 'V1');
        $this->actingAsUser($this->author);
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, ['system_prompt' => 'v2 prompt, fixed']))->assertOk();

        // 4. Approved: the release is in preparation — still V1 for everyone.
        $reviewId = $this->submit($assistant, 'organizational');
        $this->decide($reviewId, 'approve');
        $approvedId = (int) AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->value('id');
        $this->assertLiveUnchanged($assistant, $liveId, 'V1');
        $this->assertVisibleInTheStoreAs($assistant, 'V1');

        // The prepared release is not chattable and its documents are not live.
        $this->actingAsUser($this->author);
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=release,pending_release")
            ->assertOk()
            ->assertJsonPath('data.relationships.release.data.id', (string) $liveId)
            ->assertJsonPath('data.relationships.pending_release.data.id', (string) $approvedId)
            ->assertJsonPath('data.attributes.lock_reason', 'release_in_preparation');

        // 5. Ingestion confirmed: the swap replaces the live row in one step.
        $this->runIngestionMonitor($assistant->id, $approvedId);

        Event::assertDispatched(AssistantReleasePublishedEvent::class);
        $this->assertDatabaseMissing('assistant_versions', ['id' => $liveId]);
        $this->assertDatabaseHas('assistant_versions', ['id' => $approvedId, 'release_state' => 'release', 'system_prompt' => 'v2 prompt, fixed', 'release_stage' => 'organizational']);
        $this->assertVisibleInTheStoreAs($assistant, 'V2');

        // The rolling counter moved on both rows; the draft unlocked.
        self::assertSame(1, (int) AssistantVersion::query()->whereKey($approvedId)->value('version'));
        self::assertSame(1, (int) AssistantVersion::query()->whereKey($draft->id)->value('version'));
        $this->actingAsUser($this->author);
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.draft_locked', false)
            ->assertJsonPath('data.attributes.lock_reason', null);
    }

    public function testLeavingTheBuilderNeverHidesTheLiveRelease(): void
    {
        Queue::fake();

        $assistant = $this->releasedWithDraft('V1', 'V2');
        $liveId = $assistant->release()->first()->id;

        // Decline: the draft goes, the release stays exactly as it was.
        $this->actingAsUser($this->author);
        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-versions/{$assistant->draft()->value('id')}")->assertNoContent();

        $this->assertLiveUnchanged($assistant, $liveId, 'V1');
        $this->assertVisibleInTheStoreAs($assistant, 'V1');

        // Keep as private under a public release: refused. The public one
        // keeps serving and nothing is prepared.
        $this->actingAsUser($this->author);
        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-versions', $this->versionPayload(null, [], ['assistant' => $this->toOne('assistants', $assistant->id)]))
            ->assertCreated();
        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'private'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', "Assistant {$assistant->id} has a public release; a private target would demote it. Unpublish (organization admin) is the only demotion.");

        self::assertSame(0, AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->count());
        $this->assertLiveUnchanged($assistant, $liveId, 'V1');
        $this->assertVisibleInTheStoreAs($assistant, 'V1');
    }

    public function testAPrivateReleaseRunsTheSamePipeline(): void
    {
        Queue::fake();

        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE, ['name' => 'V1', 'version' => 4])->withDraft(['name' => 'V2', 'version' => 4])->create(['creator_id' => $this->author->id]);
        $liveId = $assistant->release()->first()->id;

        $this->actingAsUser($this->author);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'private'))
            ->assertOk()
            ->assertJsonPath('meta.pending_release.type', 'assistant-versions');

        self::assertSame(0, AssistantReview::query()->where('assistant_id', $assistant->id)->count());
        $this->assertLiveUnchanged($assistant, $liveId, 'V1', AssistantReleaseStage::PRIVATE);

        $approvedId = (int) AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->value('id');
        $this->runIngestionMonitor($assistant->id, $approvedId);

        $this->assertDatabaseMissing('assistant_versions', ['id' => $liveId]);
        $this->assertDatabaseHas('assistant_versions', ['id' => $approvedId, 'release_state' => 'release', 'release_stage' => 'private', 'name' => 'V2']);
        // Draft 4, release 4 -> both read 5 after the swap.
        self::assertSame(5, (int) AssistantVersion::query()->whereKey($approvedId)->value('version'));
        self::assertSame(5, (int) $assistant->draft()->value('version'));
    }

    public function testTheApprovedAndTheReleasedRowTakeNoChildWrites(): void
    {
        Queue::fake();

        $assistant = $this->releasedWithDraft('V1', 'V2');
        $assistant->draft()->first()->assistantUserPrompts()->create(['text' => 'Hello']);

        $this->decide($this->submit($assistant, 'organizational'), 'approve');
        $approvedId = (int) AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->value('id');
        $prompt = AssistantVersion::query()->whereKey($approvedId)->first()->assistantUserPrompts()->first();

        // Approved: the reviewer saw this content, the author cannot change it any more.
        $this->actingAsUser($this->author);
        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-user-prompts/{$prompt->id}")->assertStatus(422);

        $this->runIngestionMonitor($assistant->id, $approvedId);

        // Live: the release row only moves through the pipeline or unpublish.
        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-user-prompts/{$prompt->id}")->assertStatus(422);
        self::assertSame(AssistantReleaseState::RELEASE, AssistantVersion::query()->whereKey($approvedId)->first()->release_state);
        self::assertSame('Hello', $prompt->fresh()->text);
    }

    private function releasedWithDraft(string $liveName, string $draftName): Assistant
    {
        return Assistant::factory()
            ->released(AssistantReleaseStage::ORGANIZATIONAL, ['name' => $liveName, 'system_prompt' => 'v1 prompt'])
            ->withDraft(['name' => $draftName, 'system_prompt' => 'v2 prompt'])
            ->create(['creator_id' => $this->author->id]);
    }

    private function submit(Assistant $assistant, string $stage): int
    {
        $this->actingAsUser($this->author);

        return (int) $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, $stage))
            ->assertOk()
            ->json('meta.review.id');
    }

    private function decide(int $reviewId, string $transition, ?string $message = null): void
    {
        $this->actingAsUser($this->admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$reviewId}/transitions/open", [])->assertOk();

        if (null !== $message) {
            $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-reviews/{$reviewId}", ['data' => ['type' => 'assistant-reviews', 'id' => (string) $reviewId, 'attributes' => ['message' => $message]]])->assertOk();
        }

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$reviewId}/transitions/{$transition}", [])->assertOk();
    }

    /**
     * The queue is faked, so the monitor — the pipeline's completion signal —
     * runs explicitly.
     */
    private function runIngestionMonitor(int $assistantId, int $approvedVersionId): void
    {
        app(Dispatcher::class)->dispatchSync(new MonitorAssistantReleaseIngestion($assistantId, $approvedVersionId));
    }

    private function assertLiveUnchanged(Assistant $assistant, int $liveId, string $expectedName, AssistantReleaseStage $stage = AssistantReleaseStage::ORGANIZATIONAL): void
    {
        $this->assertDatabaseHas('assistant_versions', [
            'id' => $liveId,
            'assistant_id' => $assistant->id,
            'release_state' => 'release',
            'release_stage' => $stage->value,
            'name' => $expectedName,
        ]);
    }

    private function assertVisibleInTheStoreAs(Assistant $assistant, string $expectedName): void
    {
        $this->actingAsUser($this->stranger);

        $store = $this->jsonApiRaw('get', '/api/hawki/v1/assistants?filter[release_stage]=organizational,federated&include=release')->assertOk();
        $shown = collect($store->json('included'))->firstWhere('id', (string) $assistant->release()->value('id'));
        self::assertNotNull($shown, 'the live release is listed in the store');
        self::assertSame($expectedName, $shown['attributes']['name']);
    }

    private function releaseDocument(Assistant $assistant, string $stage): array
    {
        return ['data' => ['type' => 'assistants', 'id' => (string) $assistant->id, 'attributes' => ['release_stage' => $stage]]];
    }
}
