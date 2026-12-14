<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantAttachment;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use Database\Factories\Assistants\AssistantFactory;
use App\Services\Assistant\Events\AssistantDraftCreatedEvent;
use App\Services\Assistant\Events\AssistantDraftDiscardedEvent;
use App\Services\Assistant\Values\AssistantReleaseStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

/**
 * The content-row resource: creating, reading, and discarding drafts through
 * `POST` / `GET` / `DELETE /assistant-versions`.
 */
#[CoversNothing()]
class AssistantDraftTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    public function testADraftIsClonedFromTheReleaseRow(): void
    {
        Queue::fake();
        Event::fake([AssistantDraftCreatedEvent::class]);

        $owner = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL, [
            'name' => 'Live Name',
            'system_prompt' => 'live prompt',
        ])->create(['creator_id' => $owner->id]);
        $live = $assistant->release()->first();
        $live->assistantUserPrompts()->create(['text' => 'Starter']);
        $live->assistantAttachments()->create([
            'uuid' => 'live-file', 'name' => 'k.pdf', 'type' => 'document', 'mime' => 'application/pdf', 'user_id' => $owner->id,
        ]);

        $this->actingAsUser($owner);

        $response = $this->createDraft($assistant)
            ->assertCreated()
            ->assertJsonPath('data.type', 'assistant-versions')
            ->assertJsonPath('data.attributes.release_state', 'draft')
            ->assertJsonPath('data.attributes.release_stage', 'draft')
            ->assertJsonPath('data.attributes.draft_locked', false);

        $draftId = (int) $response->json('data.id');

        $this->assertDatabaseHas('assistant_versions', ['id' => $draftId, 'assistant_id' => $assistant->id, 'release_state' => 'draft', 'name' => 'Live Name', 'system_prompt' => 'live prompt', 'published_at' => null]);
        self::assertSame(['Starter'], AssistantVersion::query()->findOrFail($draftId)->assistantUserPrompts()->pluck('text')->all());

        // Files are copied, never shared: the draft owns fresh rows.
        $cloned = AssistantAttachment::query()->where('assistant_version_id', $draftId)->get();
        self::assertCount(1, $cloned);
        self::assertNotSame('live-file', $cloned->first()->uuid);
        self::assertNull($cloned->first()->rag_status);
        self::assertSame(1, $live->assistantAttachments()->count());

        Event::assertDispatched(AssistantDraftCreatedEvent::class);
    }

    public function testCreatingADraftReplacesTheExistingOne(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE, ['name' => 'Live'])->withDraft(['name' => 'Old Draft'])->create(['creator_id' => $owner->id]);
        $oldDraftId = $assistant->draft()->first()->id;

        $this->actingAsUser($owner);

        $response = $this->createDraft($assistant)->assertCreated();

        self::assertNotSame($oldDraftId, (int) $response->json('data.id'));
        $this->assertDatabaseMissing('assistant_versions', ['id' => $oldDraftId]);
        self::assertSame(1, AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'draft')->count());
    }

    public function testAnIdentityWithoutAReleaseGetsAnEmptyDraft(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $assistant = Assistant::factory()->bare()->create(['creator_id' => $owner->id]);

        $this->actingAsUser($owner);

        $first = $this->createDraft($assistant)->assertCreated();

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$first->json('data.id')}", $this->versionPayload((int) $first->json('data.id'), $this->createPayload(['name' => 'First'])))
            ->assertOk();

        // Discarding the only draft leaves the identity reachable: a new draft can always be created.
        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-versions/{$first->json('data.id')}")->assertNoContent();

        $second = $this->createDraft($assistant)->assertCreated();

        $this->assertDatabaseHas('assistant_versions', ['id' => (int) $second->json('data.id'), 'release_state' => 'draft']);
    }

    public function testTheDraftCanBeDiscarded(): void
    {
        Queue::fake();
        Event::fake([AssistantDraftDiscardedEvent::class]);

        $owner = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE, ['name' => 'Live'])->withDraft()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $draft->assistantUserPrompts()->create(['text' => 'Bye']);

        $this->actingAsUser($owner);

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-versions/{$draft->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('assistant_versions', ['id' => $draft->id]);
        $this->assertDatabaseMissing('assistant_user_prompts', ['assistant_version_id' => $draft->id]);
        // Declining the draft never touches the live release.
        $this->assertDatabaseHas('assistant_versions', ['id' => $assistant->release()->first()->id, 'release_state' => 'release', 'name' => 'Live']);

        Event::assertDispatched(AssistantDraftDiscardedEvent::class);
    }

    public function testOnlyDraftRowsCanBeDiscarded(): void
    {
        $owner = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->create(['creator_id' => $owner->id]);
        AssistantFactory::createContentRow($assistant, \App\Services\Assistant\Values\AssistantReleaseState::APPROVED, AssistantReleaseStage::PRIVATE);
        $release = $assistant->release()->first();
        $approved = $assistant->pendingRelease()->first();

        $this->actingAsUser($owner);

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-versions/{$release->id}")
            ->assertStatus(422)
            ->assertJsonPath('errors.0.detail', 'Only draft content rows can be discarded; got release_state "release".');

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-versions/{$approved->id}")
            ->assertUnprocessable();

        self::assertSame(2, AssistantVersion::query()->where('assistant_id', $assistant->id)->count());
    }

    public function testADraftCannotBeCreatedOrDiscardedWhileLocked(): void
    {
        Queue::fake();

        $owner = User::factory()->create();
        $assistant = Assistant::factory()->released()->withDraft()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'status' => 'open',
        ]));

        $this->actingAsUser($owner);

        $this->createDraft($assistant)
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', 'Assistant draft is locked (review_pending) and cannot be modified.');

        $this->jsonApiRaw('delete', "/api/hawki/v1/assistant-versions/{$draft->id}")
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', 'Assistant draft is locked (review_pending) and cannot be modified.');
    }

    public function testContentRowsAreOnlyReachableForThePrivilegedTier(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL)->withDraft()->create(['creator_id' => $owner->id]);
        $draft = $assistant->draft()->first();
        $release = $assistant->release()->first();

        // A public release is visible to everyone, its rows are not.
        $this->actingAsUser($stranger);
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")->assertOk();
        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$draft->id}")->assertForbidden();
        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$release->id}")->assertForbidden();
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=draft,release.assistant_attachments,release.ai_tools")->assertForbidden();
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=release.assistant_avatar")->assertOk();

        $this->actingAsUser($owner);
        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-versions/{$release->id}?include=assistant_attachments,ai_tools")->assertOk();
        $this->createDraft($assistant)->assertCreated();
    }

    private function createDraft(Assistant $assistant): \Illuminate\Testing\TestResponse
    {
        return $this->jsonApiRaw('post', '/api/hawki/v1/assistant-versions', $this->versionPayload(null, [], [
            'assistant' => $this->toOne('assistants', $assistant->id),
        ]));
    }
}
