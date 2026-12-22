<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantVersion;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Events\AssistantReviewSubmittedEvent;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

/**
 * `POST /assistants/{id}/actions/release`: a public target opens a review,
 * a private target starts the release pipeline. The live release row is
 * never touched by a submission, and a private target never replaces a
 * public one — unpublish is the only demotion.
 */
#[CoversNothing()]
class AssistantReleaseTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    public function testPublicTargetCreatesAnOpenReviewAndLeavesTheReleaseUntouched(): void
    {
        Event::fake([AssistantReviewSubmittedEvent::class]);

        $user = User::factory()->create();
        $assistant = Assistant::factory()
            ->released(AssistantReleaseStage::PRIVATE, ['name' => 'Live'])
            ->withDraft(['name' => 'Edited'])
            ->create(['creator_id' => $user->id]);
        $draft = $assistant->draft()->firstOrFail();

        $this->actingAsUser($user);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'organizational'))
            ->assertOk()
            ->assertJsonPath('meta.review.type', 'assistant-reviews');

        $review = AssistantReview::query()->where('assistant_id', $assistant->id)->firstOrFail();
        self::assertSame(AssistantReviewStatus::OPEN, $review->status);
        self::assertSame(AssistantReleaseStage::ORGANIZATIONAL, $review->requested_release_stage);
        self::assertSame($draft->id, $review->assistant_version_id);
        self::assertNotNull($review->submitted_at);

        $this->assertDatabaseHas('assistant_versions', ['id' => $assistant->release()->first()->id, 'name' => 'Live', 'release_state' => 'release']);

        Event::assertDispatched(AssistantReviewSubmittedEvent::class);
    }

    public function testTheReleaseNoteIsStoredOnTheDraft(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id]);
        $draft = $assistant->draft()->firstOrFail();

        $this->actingAsUser($user);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'organizational', 'Second submission, greeting fixed.'))
            ->assertOk();

        $this->assertDatabaseHas('assistant_versions', ['id' => $draft->id, 'release_note' => 'Second submission, greeting fixed.']);
    }

    public function testASubmissionLocksTheDraft(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id]);
        $draft = $assistant->draft()->firstOrFail();

        $this->actingAsUser($user);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.draft_locked', false)
            ->assertJsonPath('data.attributes.lock_reason', null);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'federated'))
            ->assertOk()
            ->assertJsonPath('data.attributes.draft_locked', true)
            ->assertJsonPath('data.attributes.lock_reason', 'review_pending');

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draft->id}", $this->versionPayload($draft->id, ['name' => 'Too late']))
            ->assertUnprocessable();

        $this->jsonApiRaw('post', '/api/hawki/v1/assistant-versions', $this->versionPayload(null, [], ['assistant' => $this->toOne('assistants', $assistant->id)]))
            ->assertUnprocessable();
    }

    public function testPrivateTargetStartsThePipelineWithoutAReview(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly(['name' => 'To be private'])->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        $response = $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'private'))
            ->assertOk()
            ->assertJsonPath('data.attributes.lock_reason', 'release_in_preparation');

        self::assertSame(0, AssistantReview::query()->where('assistant_id', $assistant->id)->count());

        $approved = AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->firstOrFail();
        self::assertSame(AssistantReleaseStage::PRIVATE, $approved->release_stage);
        self::assertSame('To be private', $approved->name);
        self::assertSame((string) $approved->id, $response->json('meta.pending_release.id'));

        // The pipeline is pending: no release row exists yet, the identity is not chattable.
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=pending_release")
            ->assertOk()
            ->assertJsonPath('data.relationships.release.data', null)
            ->assertJsonPath('data.relationships.pending_release.data.id', (string) $approved->id);
    }

    /** @return iterable<string, array{AssistantReleaseStage}> */
    public static function providePublicStages(): iterable
    {
        yield 'organizational' => [AssistantReleaseStage::ORGANIZATIONAL];

        yield 'federated' => [AssistantReleaseStage::FEDERATED];
    }

    #[DataProvider('providePublicStages')]
    public function testAPrivateTargetIsRefusedWhileAPublicReleaseIsLive(AssistantReleaseStage $stage): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $assistant = Assistant::factory()
            ->released($stage, ['name' => 'Live'])
            ->withDraft(['name' => 'Edited'])
            ->create(['creator_id' => $user->id]);
        $live = $assistant->release()->firstOrFail();
        $draft = $assistant->draft()->firstOrFail();

        $this->actingAsUser($user);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'private', 'Must not be stored.'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', "Assistant {$assistant->id} has a public release; a private target would demote it. Unpublish (organization admin) is the only demotion.");

        // Nothing moved: no prepared row, no review, no note, and the public release still serves.
        self::assertSame(0, AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->count());
        self::assertSame(0, AssistantReview::query()->where('assistant_id', $assistant->id)->count());
        $this->assertDatabaseHas('assistant_versions', ['id' => $draft->id, 'release_note' => null]);
        $this->assertDatabaseHas('assistant_versions', ['id' => $live->id, 'release_state' => 'release', 'release_stage' => $stage->value]);
    }

    public function testAPrivateTargetIsOfferedAgainOnceTheReleaseIsUnpublished(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        [$admin] = $this->orgUsers($user);
        $assistant = Assistant::factory()
            ->released(AssistantReleaseStage::ORGANIZATIONAL, ['name' => 'Live'])
            ->withDraft(['name' => 'Edited'])
            ->create(['creator_id' => $user->id]);

        $this->actingAsUser($admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/unpublish")->assertOk();

        $this->actingAsUser($user);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'private'))
            ->assertOk()
            ->assertJsonPath('meta.pending_release.type', 'assistant-versions');

        $approved = AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->firstOrFail();
        self::assertSame(AssistantReleaseStage::PRIVATE, $approved->release_stage);
        self::assertSame(0, AssistantReview::query()->where('assistant_id', $assistant->id)->count());
    }

    public function testEverySubmissionIsAFreshReviewRow(): void
    {
        $author = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $author->id]);
        [$admin, $member] = $this->orgUsers($author);

        // First submission, denied.
        $this->actingAsUser($author);
        $firstId = (int) $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'organizational'))->assertOk()->json('meta.review.id');

        $this->actingAsUser($admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$firstId}/transitions/open", [])->assertOk();
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-reviews/{$firstId}", ['data' => ['type' => 'assistant-reviews', 'id' => (string) $firstId, 'attributes' => ['message' => 'Greeting discloses data.']]])->assertOk();
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$firstId}/transitions/deny", [])->assertOk();

        // A denial is appealable: the resubmission is a new row, the denied one is history.
        $this->actingAsUser($author);
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$assistant->draft()->value('id')}", $this->versionPayload((int) $assistant->draft()->value('id'), ['greeting' => 'Fixed greeting.']))->assertOk();

        $response = $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'federated'))
            ->assertOk();

        self::assertNotSame($firstId, (int) $response->json('meta.review.id'));
        self::assertSame(2, AssistantReview::query()->where('assistant_id', $assistant->id)->count());
        $this->assertDatabaseHas('assistant_reviews', ['id' => $firstId, 'status' => AssistantReviewStatus::DENIED->value, 'message' => 'Greeting discloses data.']);
        $this->assertDatabaseHas('assistant_reviews', ['id' => $response->json('meta.review.id'), 'status' => AssistantReviewStatus::OPEN->value, 'requested_release_stage' => 'federated']);

        self::assertSame(0, $member->organizations()->where('role', 'admin')->count());
    }

    public function testCannotReleaseOthersAssistant(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $owner->id]);

        $this->actingAsUser($other);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'private'))
            ->assertForbidden();

        self::assertSame(0, AssistantReview::query()->where('assistant_id', $assistant->id)->count());
        self::assertSame(1, AssistantVersion::query()->where('assistant_id', $assistant->id)->count());
    }

    public function testGuestCannotReleaseAssistant(): void
    {
        $assistant = Assistant::factory()->draftOnly()->create();

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'private'))
            ->assertForbidden();
    }

    public function testReleaseWithAnInvalidStageReturnsValidationError(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        // `draft` is not a release target any more.
        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'draft'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/release_stage');

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'everywhere'))
            ->assertUnprocessable();
    }

    public function testReleaseRejectsTooLongNote(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'organizational', str_repeat('a', 2001)))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.source.pointer', '/data/attributes/note');

        self::assertSame(0, AssistantReview::query()->where('assistant_id', $assistant->id)->count());
    }

    public function testReleaseRequiresADraft(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->bare()->create(['creator_id' => $user->id]);

        $this->actingAsUser($user);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'private'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', "Assistant {$assistant->id} has no draft content row.");
    }

    /**
     * An org admin and a plain member of the author's organization.
     *
     * @return array{0: User, 1: User}
     */
    private function orgUsers(User $author): array
    {
        $organization = Organization::first() ?? Organization::create(['name' => 'Release Test Org']);
        $organization->users()->attach($author);

        $admin = User::factory()->create();
        $organization->users()->attach($admin, ['role' => 'admin']);

        $member = User::factory()->create();
        $organization->users()->attach($member, ['role' => 'member']);

        return [$admin, $member];
    }

    private function releaseDocument(Assistant $assistant, string $stage, ?string $note = null): array
    {
        $attributes = ['release_stage' => $stage];
        if (null !== $note) {
            $attributes['note'] = $note;
        }

        return ['data' => ['type' => 'assistants', 'id' => (string) $assistant->id, 'attributes' => $attributes]];
    }
}
