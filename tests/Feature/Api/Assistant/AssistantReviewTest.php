<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantVersion;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReviewStatus;
use App\Services\AssistantKnowledge\Jobs\MonitorAssistantReleaseIngestion;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

/**
 * Decisions are transitions on append-only review rows. Evaluation order per
 * transition: policy (403) → record conditions (422) → machine legality
 * (422); nothing is written before all checks pass.
 */
#[CoversNothing()]
class AssistantReviewTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    private User $author;

    private User $admin;

    private User $member;

    private Assistant $assistant;

    private AssistantVersion $draft;

    protected function setUp(): void
    {
        parent::setUp();

        // The factory files new assistants under the first organization.
        $organization = Organization::first() ?? Organization::create(['name' => 'Review Org']);
        $this->author = User::factory()->create();
        $organization->users()->attach($this->author);
        $this->admin = User::factory()->create();
        $organization->users()->attach($this->admin, ['role' => 'admin']);
        $this->member = User::factory()->create();
        $organization->users()->attach($this->member, ['role' => 'member']);

        $this->assistant = Assistant::factory()->draftOnly()->create(['creator_id' => $this->author->id]);
        $this->draft = $this->assistant->draft()->firstOrFail();
    }

    // --- Submission ---

    public function testASubmissionCreatesAnOpenReviewRow(): void
    {
        $review = $this->submit('organizational');

        $this->assertDatabaseHas('assistant_reviews', [
            'id' => $review->id,
            'assistant_id' => $this->assistant->id,
            'assistant_version_id' => $this->draft->id,
            'status' => AssistantReviewStatus::OPEN->value,
            'requested_release_stage' => 'organizational',
        ]);
    }

    public function testASubmissionIsReadableByTheAuthor(): void
    {
        $review = $this->submit('organizational');

        $this->actingAsUser($this->author);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-reviews/{$review->id}?include=assistant,assistant_version")
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'open')
            ->assertJsonPath('data.relationships.assistant_version.data.id', (string) $this->draft->id);
    }

    // --- Who may transition ---

    public function testTheAuthorCannotOpenOrDecideTheirOwnReview(): void
    {
        $review = $this->submit('organizational');
        $this->actingAsUser($this->author);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/open", [])->assertForbidden();

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/approve", [])->assertForbidden();

        $this->assertDatabaseHas('assistant_reviews', ['id' => $review->id, 'status' => AssistantReviewStatus::OPEN->value]);
    }

    public function testAnOrgMemberCannotDecideReviews(): void
    {
        $review = $this->submit('organizational');
        $this->actingAsUser($this->member);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/open", [])->assertForbidden();
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-reviews/{$review->id}", $this->reviewDocument($review, ['message' => 'hi']))->assertForbidden();

        $this->actingAsUser(User::factory()->create());
        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-reviews/{$review->id}")->assertForbidden();
    }

    public function testAnOrgAdminOfAnotherOrganizationCannotDecide(): void
    {
        $review = $this->submit('organizational');

        $otherOrganization = Organization::create(['name' => 'Elsewhere']);
        $foreignAdmin = User::factory()->create();
        $otherOrganization->users()->attach($foreignAdmin, ['role' => 'admin']);

        $this->actingAsUser($foreignAdmin);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/open", [])->assertForbidden();
        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-reviews/{$review->id}")->assertForbidden();
    }

    public function testGuestsCannotReachReviews(): void
    {
        $review = AssistantReview::unguarded(function (): AssistantReview {
            return AssistantReview::query()->create([
                'assistant_id' => $this->assistant->id,
                'assistant_version_id' => $this->draft->id,
                'status' => AssistantReviewStatus::OPEN,
            ]);
        });

        $this->jsonApiRaw('get', '/api/hawki/v1/assistant-reviews')->assertStatus(401);
        $this->jsonApiRaw('get', "/api/hawki/v1/assistant-reviews/{$review->id}")->assertStatus(401);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/open", [])->assertForbidden();
    }

    public function testTheAuthorCanCancelAnOpenReview(): void
    {
        $review = $this->submit('organizational');

        $this->actingAsUser($this->author);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/cancel", [])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'canceled');

        // Cancellation unlocks the draft and ends the submission for good.
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$this->draft->id}", $this->versionPayload($this->draft->id, ['name' => 'Back to work']))
            ->assertOk();

        $this->actingAsUser($this->admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/open", [])->assertUnprocessable();
    }

    // --- The reviewer's path ---

    public function testOpenMovesTheReviewInProgressAndRecordsTheReviewer(): void
    {
        $review = $this->submit('organizational');

        $this->actingAsUser($this->admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/open", [])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'in_progress');

        $this->assertDatabaseHas('assistant_reviews', ['id' => $review->id, 'status' => AssistantReviewStatus::IN_PROGRESS->value, 'reviewer_id' => $this->admin->id]);

        // A second open is an illegal pair: nothing changes.
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/open", [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', 'Review transition "open" is illegal from state "in_progress". Allowed transitions: approve, deny.');
    }

    public function testOnlyTheReviewerWritesTheMessageWhileTheReviewRuns(): void
    {
        $review = $this->submit('organizational');

        $this->actingAsUser($this->admin);
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-reviews/{$review->id}", $this->reviewDocument($review, ['message' => 'early']))
            ->assertForbidden();

        $this->transition($review->id, 'open');

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-reviews/{$review->id}", $this->reviewDocument($review, ['message' => 'The greeting discloses personal data.']))
            ->assertOk()
            ->assertJsonPath('data.attributes.message', 'The greeting discloses personal data.');

        // The status is not writable: decisions are transitions.
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-reviews/{$review->id}", ['data' => ['type' => 'assistant-reviews', 'id' => (string) $review->id, 'attributes' => ['status' => 'approved']]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', 'The review status is not writable; post a transition instead.');

        $this->assertDatabaseHas('assistant_reviews', ['id' => $review->id, 'status' => AssistantReviewStatus::IN_PROGRESS->value]);
    }

    public function testDenyRequiresAMessageAndUnlocksTheDraft(): void
    {
        $review = $this->submit('organizational');
        $this->transition($review->id, 'open');

        $this->actingAsUser($this->admin);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/deny", [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', "Review {$review->id} cannot be denied without a non-empty message.");

        $this->assertDatabaseHas('assistant_reviews', ['id' => $review->id, 'status' => AssistantReviewStatus::IN_PROGRESS->value]);

        // A denial is two requests: PATCH the message, then post the transition.
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-reviews/{$review->id}", $this->reviewDocument($review, ['message' => 'Not yet.']))->assertOk();
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/deny", [])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'denied');

        $this->assertDatabaseHas('assistant_reviews', ['id' => $review->id, 'status' => AssistantReviewStatus::DENIED->value, 'message' => 'Not yet.', 'reviewer_id' => $this->admin->id]);

        // The denial changes nothing but the review row: the draft is editable again.
        $this->actingAsUser($this->author);
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$this->draft->id}", $this->versionPayload($this->draft->id, ['name' => 'Revised']))
            ->assertOk();
    }

    public function testApproveStartsTheReleasePipelineWithoutTouchingTheLiveRelease(): void
    {
        Queue::fake();

        $assistant = Assistant::factory()
            ->released(AssistantReleaseStage::PRIVATE, ['name' => 'Live', 'system_prompt' => 'live prompt'])
            ->withDraft(['name' => 'Next', 'system_prompt' => 'next prompt'])
            ->create(['creator_id' => $this->author->id]);
        $liveId = $assistant->release()->firstOrFail()->id;

        $this->actingAsUser($this->author);
        $reviewId = (int) $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, 'organizational'))->assertOk()->json('meta.review.id');
        $this->transition($reviewId, 'open');

        $this->actingAsUser($this->admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$reviewId}/transitions/approve", [])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'approved');

        $approved = AssistantVersion::query()->where('assistant_id', $assistant->id)->where('release_state', 'approved')->firstOrFail();
        self::assertSame('next prompt', $approved->system_prompt);
        self::assertSame(AssistantReleaseStage::ORGANIZATIONAL, $approved->release_stage);

        // The review points at the prepared release; the live row did not move.
        $this->assertDatabaseHas('assistant_reviews', ['id' => $reviewId, 'status' => AssistantReviewStatus::APPROVED->value, 'assistant_version_id' => $approved->id]);
        $this->assertDatabaseHas('assistant_versions', ['id' => $liveId, 'release_state' => 'release', 'system_prompt' => 'live prompt', 'release_stage' => 'private']);

        // The draft stays locked while the release is in preparation.
        $this->actingAsUser($this->author);
        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=pending_release")
            ->assertOk()
            ->assertJsonPath('data.attributes.draft_locked', true)
            ->assertJsonPath('data.attributes.lock_reason', 'release_in_preparation')
            ->assertJsonPath('data.relationships.pending_release.data.id', (string) $approved->id);
    }

    public function testAbortRetractsAnApprovalWhoseReleaseIsStillInPreparation(): void
    {
        Queue::fake();

        $review = $this->submit('organizational');
        $this->transition($review->id, 'open');
        $this->transition($review->id, 'approve');

        // The reviewer forgot to check something: back to in progress, same review.
        $this->actingAsUser($this->admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/abort", [])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'in_progress');

        $this->assertDatabaseHas('assistant_reviews', ['id' => $review->id, 'status' => AssistantReviewStatus::IN_PROGRESS->value, 'reviewer_id' => $this->admin->id, 'assistant_version_id' => $this->draft->id]);
        self::assertSame(0, AssistantVersion::query()->where('assistant_id', $this->assistant->id)->where('release_state', 'approved')->count());

        // The draft stays locked: the review continues.
        $this->actingAsUser($this->author);
        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$this->draft->id}", $this->versionPayload($this->draft->id, ['name' => 'Nope']))
            ->assertUnprocessable();

        // The author has no public abort.
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/abort", [])->assertForbidden();
    }

    public function testAbortAnswersUnprocessableWithoutAnApprovedRow(): void
    {
        Queue::fake();

        $review = $this->submit('organizational');
        $this->transition($review->id, 'open');
        $this->transition($review->id, 'approve');

        // The swap ran meanwhile: the approved row became the release row.
        AssistantVersion::query()->where('assistant_id', $this->assistant->id)->where('release_state', 'approved')->update(['release_state' => 'release']);

        $this->actingAsUser($this->admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/abort", [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', "Assistant {$this->assistant->id} has no release currently in preparation.");
    }

    /**
     * An identity has one prepared row. Once a review's own release is live,
     * that row belongs to a later submission — taking it back would drop it
     * and strand the later review, approved with nothing in preparation.
     */
    public function testAbortIsRefusedOnceTheReviewOwnReleaseIsLive(): void
    {
        Queue::fake();

        $first = $this->submit('organizational');
        $this->transition($first->id, 'open');
        $this->transition($first->id, 'approve');
        $releasedId = (int) AssistantVersion::query()->where('assistant_id', $this->assistant->id)->where('release_state', 'approved')->value('id');
        app(Dispatcher::class)->dispatchSync(new MonitorAssistantReleaseIngestion($this->assistant->id, $releasedId));

        // The author's next submission is approved and still being prepared.
        $second = $this->submit('organizational');
        $this->transition($second->id, 'open');
        $this->transition($second->id, 'approve');
        $preparedId = (int) AssistantVersion::query()->where('assistant_id', $this->assistant->id)->where('release_state', 'approved')->value('id');

        $this->actingAsUser($this->admin);
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$first->id}/transitions/abort", [])->assertUnprocessable();

        $this->assertDatabaseHas('assistant_reviews', ['id' => $first->id, 'status' => AssistantReviewStatus::APPROVED->value]);
        $this->assertDatabaseHas('assistant_reviews', ['id' => $second->id, 'status' => AssistantReviewStatus::APPROVED->value]);
        $this->assertDatabaseHas('assistant_versions', ['id' => $releasedId, 'release_state' => 'release']);
        $this->assertDatabaseHas('assistant_versions', ['id' => $preparedId, 'release_state' => 'approved']);

        // The review that approved the prepared row may still take it back.
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$second->id}/transitions/abort", [])
            ->assertOk()
            ->assertJsonPath('data.attributes.status', 'in_progress');
    }

    /** The review queue reads newest first; a sort the schema does not declare is a 400, never ignored. */
    public function testTheQueueSortsByCreationTimeNewestFirst(): void
    {
        $first = $this->submit('organizational');
        $this->travel(1)->seconds();
        // The first submission locks its draft, so the second one comes from another assistant.
        $other = Assistant::factory()->draftOnly()->create([
            'creator_id' => $this->author->id,
            'organization_id' => $this->assistant->organization_id,
        ]);
        $second = $this->submitAssistant($other, $this->author, 'organizational');

        $this->actingAsUser($this->admin);

        $newestFirst = $this->jsonApiRaw('get', '/api/hawki/v1/assistant-reviews?sort=-created_at')->assertOk();
        self::assertSame(
            [(string) $second->id, (string) $first->id],
            array_column($newestFirst->json('data'), 'id')
        );

        $oldestFirst = $this->jsonApiRaw('get', '/api/hawki/v1/assistant-reviews?sort=created_at')->assertOk();
        self::assertSame(
            [(string) $first->id, (string) $second->id],
            array_column($oldestFirst->json('data'), 'id')
        );

        $this->jsonApiRaw('get', '/api/hawki/v1/assistant-reviews?sort=-message')
            ->assertStatus(400)
            ->assertJsonPath('errors.0.detail', 'jsonapi-validation::validation.allowed_sort_parameters.singular');
    }

    public function testTheTransitionNameSpaceIsClosed(): void
    {
        $review = $this->submit('organizational');

        $this->actingAsUser($this->admin);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/reopen", [])->assertNotFound();
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/needs_revision", [])->assertNotFound();
    }

    public function testAnIllegalTransitionWritesNothing(): void
    {
        $review = $this->submit('organizational');

        $this->actingAsUser($this->admin);

        // Record conditions come first (deny needs a message); approve has none,
        // so the machine's error contract is what answers.
        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/deny", [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', "Review {$review->id} cannot be denied without a non-empty message.");

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/approve", [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', 'Review transition "approve" is illegal from state "open". Allowed transitions: open, cancel.');

        $this->assertDatabaseHas('assistant_reviews', ['id' => $review->id, 'status' => AssistantReviewStatus::OPEN->value, 'reviewer_id' => null, 'reviewed_at' => null]);
    }

    // --- Queue ---

    public function testTheQueueIsScopedAndFilterableByStatus(): void
    {
        $foreignOrganization = Organization::create(['name' => 'Elsewhere']);
        $foreignAuthor = User::factory()->create();
        $foreignOrganization->users()->attach($foreignAuthor);

        $open = $this->submit('organizational');
        $this->transition($open->id, 'open');
        $inProgress = $this->submitFor($this->author, 'federated');
        $denied = $this->submitFor($this->author, 'organizational');
        $this->transition($denied->id, 'open');
        AssistantReview::query()->whereKey($denied->id)->update(['message' => 'no', 'status' => AssistantReviewStatus::DENIED->value]);
        // The foreign author's assistant lives in THEIR organization.
        $foreignAssistant = Assistant::factory()->draftOnly()->create([
            'creator_id' => $foreignAuthor->id,
            'organization_id' => $foreignOrganization->id,
        ]);
        $this->actingAsUser($foreignAuthor);
        $foreignId = (int) $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$foreignAssistant->id}/actions/release", $this->releaseDocument($foreignAssistant, 'organizational'))->assertOk()->json('meta.review.id');
        $foreign = AssistantReview::query()->findOrFail($foreignId);

        $this->actingAsUser($this->admin);

        $response = $this->jsonApiRaw('get', '/api/hawki/v1/assistant-reviews?filter[status]=open,in_progress&include=assistant');
        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        self::assertEqualsCanonicalizing([$open->id, $inProgress->id], $ids);
        self::assertNotContains($foreign->id, $ids);
        self::assertSame('assistants', $response->json('included.0.type'));

        $all = $this->jsonApiRaw('get', '/api/hawki/v1/assistant-reviews')->assertOk();
        self::assertEqualsCanonicalizing([$open->id, $inProgress->id, $denied->id], collect($all->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all());

        // The author sees their own submissions, never the org-wide queue.
        $this->actingAsUser($this->author);
        $mine = $this->jsonApiRaw('get', '/api/hawki/v1/assistant-reviews')->assertOk();
        self::assertEqualsCanonicalizing([$open->id, $inProgress->id, $denied->id], collect($mine->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all());
    }

    public function testThePermissionsProbeReportsTheReviewerCapability(): void
    {
        $this->actingAsUser($this->admin);
        $this->jsonApiRaw('get', '/api/hawki/v1/assistant-reviews/actions/permissions')
            ->assertOk()
            ->assertJsonPath('data.updateAny', 'ALLOWED');

        $this->actingAsUser($this->member);
        $this->jsonApiRaw('get', '/api/hawki/v1/assistant-reviews/actions/permissions')
            ->assertOk()
            ->assertJsonPath('data.updateAny', 'DENIED');
    }

    // --- Helpers ---

    /**
     * Submits the test's own assistant (valid while nothing is pending).
     */
    private function submit(string $stage): AssistantReview
    {
        return $this->submitAssistant($this->assistant, $this->author, $stage);
    }

    /**
     * Submits a fresh assistant of the given author — a pending review locks
     * its draft, so concurrent submissions need their own assistants.
     */
    private function submitFor(User $author, string $stage): AssistantReview
    {
        return $this->submitAssistant(Assistant::factory()->draftOnly()->create(['creator_id' => $author->id]), $author, $stage);
    }

    private function submitAssistant(Assistant $assistant, User $author, string $stage): AssistantReview
    {
        $this->actingAsUser($author);
        $reviewId = (int) $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", $this->releaseDocument($assistant, $stage))
            ->assertOk()
            ->json('meta.review.id');

        return AssistantReview::query()->findOrFail($reviewId);
    }

    private function transition(int $reviewId, string $transition): void
    {
        $this->actingAsUser($this->admin);

        $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$reviewId}/transitions/{$transition}", [])->assertOk();
    }

    private function reviewDocument(AssistantReview $review, array $attributes): array
    {
        return ['data' => ['type' => 'assistant-reviews', 'id' => (string) $review->id, 'attributes' => $attributes]];
    }

    private function releaseDocument(Assistant $assistant, string $stage): array
    {
        return ['data' => ['type' => 'assistants', 'id' => (string) $assistant->id, 'attributes' => ['release_stage' => $stage]]];
    }
}
