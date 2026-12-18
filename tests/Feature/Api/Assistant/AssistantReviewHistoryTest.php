<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\User;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversNothing;
use Tests\Feature\Api\Assistant\Fixtures\Assistant as AssistantFixture;
use Tests\TestCase;

/**
 * The review rows are the append-only history: every submission inserts a
 * fresh row, a decision is a transition recorded on that row, and no decided
 * row is ever rewritten.
 */
#[CoversNothing()]
class AssistantReviewHistoryTest extends TestCase
{
    use AssistantFixture;
    use RefreshDatabase;

    public function testADenialRequiresANonEmptyMessage(): void
    {
        [$assistant] = $this->submittedAssistant();
        $this->actingAsUser($this->createAdmin($assistant));

        $review = $this->latestReview($assistant);
        $this->transition($review, 'open')->assertOk();

        $this->transition($review, 'deny')
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.detail', sprintf('Review %d cannot be denied without a non-empty message.', $review->id));

        $review->refresh();
        static::assertSame(AssistantReviewStatus::IN_PROGRESS, $review->status);
        static::assertNull($review->reviewed_at);
    }

    public function testADenialIsRecordedOnTheReviewRowWithItsMessage(): void
    {
        [$assistant] = $this->submittedAssistant();
        $admin = $this->createAdmin($assistant);
        $this->actingAsUser($admin);

        $review = $this->latestReview($assistant);
        $this->transition($review, 'open')->assertOk();
        $this->setMessage($review, 'Please tighten the greeting.')->assertOk();
        $this->transition($review, 'deny')->assertOk();

        $this->assertDatabaseHas('assistant_reviews', [
            'id' => $review->id,
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::DENIED->value,
            'message' => 'Please tighten the greeting.',
            'reviewer_id' => $admin->id,
            'requested_release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
        ]);

        $review->refresh();
        static::assertNotNull($review->submitted_at);
        static::assertNotNull($review->reviewed_at);
    }

    public function testItRecordsApprovalWithoutAMessage(): void
    {
        [$assistant] = $this->submittedAssistant();
        $this->actingAsUser($this->createAdmin($assistant));

        $review = $this->latestReview($assistant);
        $this->transition($review, 'open')->assertOk();
        $this->transition($review, 'approve')->assertOk();

        $review->refresh();
        static::assertSame(AssistantReviewStatus::APPROVED, $review->status);
        static::assertNull($review->message);
        static::assertNotNull($review->reviewed_at);

        // The approved content waits in the release pipeline, and the review points at it.
        static::assertSame($assistant->pendingRelease()->first()->id, $review->assistant_version_id);
    }

    public function testAnIllegalTransitionLeavesTheHistoryUntouched(): void
    {
        [$assistant] = $this->submittedAssistant();
        $this->actingAsUser($this->createAdmin($assistant));

        $review = $this->latestReview($assistant);
        $this->transition($review, 'open')->assertOk();
        $this->transition($review, 'approve')->assertOk();
        $decidedAt = $review->fresh()->reviewed_at;

        // A decided row is history: the same decision is not recorded twice.
        $response = $this->transition($review, 'approve')->assertUnprocessable();
        static::assertStringContainsString('Review transition "approve" is illegal from state "approved"', (string) $response->json('errors.0.detail'));

        $review->refresh();
        static::assertSame(AssistantReviewStatus::APPROVED, $review->status);
        static::assertEquals($decidedAt, $review->reviewed_at);
        static::assertSame(1, $assistant->reviews()->count());
    }

    public function testItKeepsTheDecisionHistoryAcrossResubmissions(): void
    {
        [$assistant, $creator] = $this->submittedAssistant();
        $draftId = (int) $assistant->draft()->first()->id;
        $admin = $this->createAdmin($assistant);

        $this->actingAsUser($admin);

        $firstReview = $this->latestReview($assistant);
        $this->transition($firstReview, 'open')->assertOk();
        $this->setMessage($firstReview, 'Please tighten the greeting.')->assertOk();
        $this->transition($firstReview, 'deny')->assertOk();

        // The denial unlocks the draft: the author edits and resubmits.
        $this->actingAsUser($creator);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.draft_locked', false)
            ->assertJsonPath('data.attributes.lock_reason', null);

        $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-versions/{$draftId}", $this->versionPayload($draftId, [
            'greeting' => 'Welcome!',
        ]))->assertOk();

        $secondReview = $this->submit($assistant);

        // The reopened round is a fresh row; the previous decision survives untouched.
        static::assertNotSame($firstReview->id, $secondReview->id);
        static::assertSame(AssistantReviewStatus::OPEN, $secondReview->status);
        static::assertNull($secondReview->message);
        static::assertNull($secondReview->reviewed_at);
        static::assertSame($draftId, $secondReview->assistant_version_id);

        $firstReview->refresh();
        static::assertSame(AssistantReviewStatus::DENIED, $firstReview->status);
        static::assertSame('Please tighten the greeting.', $firstReview->message);

        $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}")
            ->assertOk()
            ->assertJsonPath('data.attributes.draft_locked', true)
            ->assertJsonPath('data.attributes.lock_reason', 'review_pending');

        $this->actingAsUser($admin);

        $this->transition($secondReview, 'open')->assertOk();
        $this->setMessage($secondReview, 'Still not ready.')->assertOk();
        $this->transition($secondReview, 'deny')->assertOk();

        $history = $assistant->reviews()->orderBy('id')->get();

        static::assertCount(2, $history);
        static::assertSame(['denied', 'denied'], $history->map(static fn (AssistantReview $review): string => $review->status->value)->all());
        static::assertSame(['Please tighten the greeting.', 'Still not ready.'], $history->pluck('message')->all());
        static::assertSame([$draftId, $draftId], $history->pluck('assistant_version_id')->all());
    }

    public function testTheAssistantDetailSurfacesTheReviewHistory(): void
    {
        [$assistant] = $this->submittedAssistant();
        $admin = $this->createAdmin($assistant);

        $this->actingAsUser($admin);

        $denied = $this->latestReview($assistant);
        $this->transition($denied, 'open')->assertOk();
        $this->setMessage($denied, 'Please tighten the greeting.')->assertOk();
        $this->transition($denied, 'deny')->assertOk();

        $this->actingAsUser($assistant->creator);
        $open = $this->submit($assistant);

        $this->actingAsUser($admin);

        $response = $this->jsonApiRaw('get', "/api/hawki/v1/assistants/{$assistant->id}?include=reviews")
            ->assertOk()
            ->assertJsonPath('data.relationships.reviews.data', [
                ['type' => 'assistant-reviews', 'id' => (string) $denied->id],
                ['type' => 'assistant-reviews', 'id' => (string) $open->id],
            ]);

        $reviews = collect($response->json('included'))
            ->where('type', 'assistant-reviews')
            ->keyBy('id');

        static::assertSame('denied', $reviews[(string) $denied->id]['attributes']['status']);
        static::assertSame('Please tighten the greeting.', $reviews[(string) $denied->id]['attributes']['message']);
        static::assertSame('open', $reviews[(string) $open->id]['attributes']['status']);
        static::assertNull($reviews[(string) $open->id]['attributes']['message']);
    }

    /**
     * An assistant whose creator submitted its draft for an organizational
     * release: one open review row, the draft locked.
     *
     * @return array{0: Assistant, 1: User}
     */
    private function submittedAssistant(): array
    {
        $creator = User::factory()->create();
        $assistant = Assistant::factory()->withDraft()->create(['creator_id' => $creator->id]);

        $this->actingAsUser($creator);
        $review = $this->submit($assistant);

        static::assertSame(AssistantReviewStatus::OPEN, $review->status);
        static::assertNotNull($review->submitted_at);

        return [$assistant, $creator];
    }

    /**
     * Submits the assistant's draft for an organizational release as the
     * acting user; each call inserts a fresh review row.
     */
    private function submit(Assistant $assistant): AssistantReview
    {
        $response = $this->jsonApiRaw('post', "/api/hawki/v1/assistants/{$assistant->id}/actions/release", [
            'data' => [
                'type' => 'assistants',
                'id' => (string) $assistant->id,
                'attributes' => [
                    'release_stage' => AssistantReleaseStage::ORGANIZATIONAL->value,
                ],
            ],
        ])
            ->assertOk();

        return AssistantReview::query()->findOrFail((int) $response->json('meta.review.id'));
    }

    private function latestReview(Assistant $assistant): AssistantReview
    {
        return $assistant->reviews()->latest('id')->firstOrFail();
    }

    private function transition(AssistantReview $review, string $transition): TestResponse
    {
        return $this->jsonApiRaw('post', "/api/hawki/v1/assistant-reviews/{$review->id}/transitions/{$transition}");
    }

    private function setMessage(AssistantReview $review, string $message): TestResponse
    {
        return $this->jsonApiRaw('patch', "/api/hawki/v1/assistant-reviews/{$review->id}", [
            'data' => [
                'type' => 'assistant-reviews',
                'id' => (string) $review->id,
                'attributes' => [
                    'message' => $message,
                ],
            ],
        ]);
    }

    private function createAdmin(Assistant $assistant): User
    {
        $user = User::factory()->create();
        $user->organizations()->attach($assistant->organization_id, ['role' => 'admin']);

        return $user;
    }
}
