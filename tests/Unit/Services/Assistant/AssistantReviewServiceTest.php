<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\User;
use App\Services\Assistant\AssistantReviewService;
use App\Services\Assistant\Exceptions\AssistantReleaseNotInPreparationException;
use App\Services\Assistant\Exceptions\AssistantReviewIllegalTransitionException;
use App\Services\Assistant\Exceptions\AssistantReviewMessageMissingException;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Values\AssistantLockReason;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(AssistantReviewService::class)]
class AssistantReviewServiceTest extends TestCase
{
    use RefreshDatabase;

    public function testOpenRecordsReviewer(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create();
        $reviewer = User::factory()->create();
        $review = $this->openReview($assistant);

        $result = app(AssistantReviewService::class)->open($review, $reviewer);

        self::assertSame(AssistantReviewStatus::IN_PROGRESS, $result->status);
        self::assertSame($reviewer->id, $result->reviewer_id);
    }

    public function testDenyRequiresMessageAndUnlocksDraft(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create();
        $reviewer = User::factory()->create();
        $review = $this->openReview($assistant);
        $repository = app(AssistantRepository::class);
        $service = app(AssistantReviewService::class);

        $service->open($review, $reviewer);

        try {
            $service->deny($review, $reviewer);
            self::fail('Expected AssistantReviewMessageMissingException');
        } catch (AssistantReviewMessageMissingException) {
            self::assertSame(AssistantLockReason::REVIEW_PENDING, $repository->draftLockReason($assistant->id));
        }

        $review->message = 'The greeting discloses personal data.';
        $review->save();
        $service->deny($review, $reviewer);

        self::assertSame(AssistantReviewStatus::DENIED, $review->refresh()->status);
        self::assertNull($repository->draftLockReason($assistant->id), 'denial unlocks the draft');
        self::assertSame(AssistantReleaseStage::PRIVATE, $assistant->release()->first()->release_stage, 'release untouched');
    }

    public function testApproveStartsPipelineAndRepointsReview(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create();
        $reviewer = User::factory()->create();
        $service = app(AssistantReviewService::class);
        $repository = app(AssistantRepository::class);

        $draft = $assistant->draft()->first();
        $review = AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'assistant_version_id' => $draft->id,
            'status' => AssistantReviewStatus::IN_PROGRESS,
            'requested_release_stage' => AssistantReleaseStage::ORGANIZATIONAL,
        ]));

        $result = $service->approve($review, $reviewer);

        self::assertSame(AssistantReviewStatus::APPROVED, $result->status);
        $approved = $repository->approvedRow($assistant->id);
        self::assertNotNull($approved);
        self::assertSame($approved->id, $result->assistant_version_id, 'review re-pointed to approved row');
        self::assertSame(AssistantReleaseStage::ORGANIZATIONAL, $approved->release_stage);
        self::assertSame(AssistantLockReason::RELEASE_IN_PREPARATION, $repository->draftLockReason($assistant->id));
        self::assertSame(AssistantReleaseState::RELEASE, $assistant->release()->first()->release_state, 'live release untouched');
    }

    public function testAbortReturnsReviewToInProgressKeepsReviewerAndDeletesApprovedRow(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create();
        $reviewer = User::factory()->create();
        $service = app(AssistantReviewService::class);
        $repository = app(AssistantRepository::class);

        $draft = $assistant->draft()->first();
        $review = AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'assistant_version_id' => $draft->id,
            'status' => AssistantReviewStatus::IN_PROGRESS,
            'requested_release_stage' => AssistantReleaseStage::ORGANIZATIONAL,
        ]));
        $service->approve($review, $reviewer);

        $result = $service->abort($review, $reviewer);

        self::assertSame(AssistantReviewStatus::IN_PROGRESS, $result->status);
        self::assertSame($reviewer->id, $result->reviewer_id);
        self::assertNull($repository->approvedRow($assistant->id), 'approved row deleted');
        self::assertSame($draft->id, $result->assistant_version_id, 'review re-pointed back to the draft');
        self::assertSame(AssistantLockReason::REVIEW_PENDING, $repository->draftLockReason($assistant->id), 'draft stays locked');
    }

    public function testAbortAnswers422WhenNoApprovedRowExists(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create();
        $reviewer = User::factory()->create();
        $review = $this->openReview($assistant);
        app(AssistantReviewService::class)->open($review, $reviewer);

        // Approved status without an approved row (release already live).
        $review->status = AssistantReviewStatus::APPROVED;
        $review->save();

        $this->expectException(AssistantReleaseNotInPreparationException::class);
        app(AssistantReviewService::class)->abort($review, $reviewer);
    }

    public function testCancelOnlyFromOpen(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create();
        $reviewer = User::factory()->create();
        $service = app(AssistantReviewService::class);
        $review = $this->openReview($assistant);

        $service->cancel($review, $reviewer);

        self::assertSame(AssistantReviewStatus::CANCELED, $review->refresh()->status);

        $this->expectException(AssistantReviewIllegalTransitionException::class);
        $service->cancel($review, $reviewer);
    }

    public function testEveryDenialLeavesResubmissionOpen(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create();
        $reviewer = User::factory()->create();
        $service = app(AssistantReviewService::class);

        $review = $this->openReview($assistant);
        $service->open($review, $reviewer);
        $review->message = 'No';
        $review->save();
        $service->deny($review, $reviewer);

        $fresh = $this->openReview($assistant);

        self::assertSame(AssistantReviewStatus::OPEN, $fresh->status);
        self::assertSame(2, AssistantReview::query()->where('assistant_id', $assistant->id)->count(), 'resubmission is a fresh row');
    }

    private function openReview(Assistant $assistant): AssistantReview
    {
        return AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'assistant_version_id' => $assistant->draft()->value('id'),
            'status' => AssistantReviewStatus::OPEN,
            'requested_release_stage' => AssistantReleaseStage::ORGANIZATIONAL,
        ]));
    }
}
