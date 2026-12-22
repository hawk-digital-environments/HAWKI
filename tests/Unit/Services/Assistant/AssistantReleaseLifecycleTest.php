<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantSubmissionBlock;
use App\Models\User;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\Exceptions\AssistantDraftLockedException;
use App\Services\Assistant\Exceptions\AssistantReleaseDemotionException;
use App\Services\Assistant\Exceptions\AssistantReleaseNotInPreparationException;
use App\Services\Assistant\Exceptions\AssistantReleaseReviewGatedException;
use App\Services\Assistant\Exceptions\AssistantSubmissionBlockedException;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Repositories\AssistantSubmissionBlockRepository;
use App\Services\Assistant\AssistantSubmissionBlockService;
use App\Services\Assistant\Values\AssistantLockReason;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use Database\Factories\Assistants\AssistantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(AssistantService::class)]
#[CoversClass(AssistantSubmissionBlockService::class)]
class AssistantReleaseLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function testPublicTargetCreatesOpenReviewAndLeavesReleaseUntouched(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE, ['name' => 'Live'])->withDraft(['name' => 'Edited'])->create(['creator_id' => $user->id]);

        app(AssistantService::class)->release($assistant, AssistantReleaseStage::ORGANIZATIONAL, 'Please review', $user);

        $review = AssistantReview::query()->where('assistant_id', $assistant->id)->firstOrFail();
        self::assertSame(AssistantReviewStatus::OPEN, $review->status);
        self::assertSame(AssistantReleaseStage::ORGANIZATIONAL, $review->requested_release_stage);
        self::assertNotNull($review->submitted_at);
        self::assertSame($assistant->draft()->value('id'), $review->assistant_version_id);
        self::assertSame('Please review', $assistant->draft()->first()->release_note);

        $repository = app(AssistantRepository::class);
        self::assertSame(AssistantLockReason::REVIEW_PENDING, $repository->draftLockReason($assistant->id));
        self::assertNull($repository->approvedRow($assistant->id), 'no pipeline for the public path yet');
        self::assertSame('Live', $assistant->release()->first()->name);
        self::assertSame(AssistantReleaseStage::PRIVATE, $assistant->release()->first()->release_stage);
    }

    public function testPrivateTargetStartsPipelineWithoutReview(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create(['creator_id' => $user->id]);

        app(AssistantService::class)->release($assistant, AssistantReleaseStage::PRIVATE, null, $user);

        $repository = app(AssistantRepository::class);
        self::assertSame(0, AssistantReview::query()->where('assistant_id', $assistant->id)->count());
        $approved = $repository->approvedRow($assistant->id);
        self::assertNotNull($approved);
        self::assertSame(AssistantReleaseStage::PRIVATE, $approved->release_stage);
        self::assertSame(AssistantLockReason::RELEASE_IN_PREPARATION, $repository->draftLockReason($assistant->id));
    }

    public function testPrivateTargetIsRefusedWhileAPublicReleaseIsLive(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL)->withDraft()->create(['creator_id' => $user->id]);

        $this->expectException(AssistantReleaseDemotionException::class);
        app(AssistantService::class)->release($assistant, AssistantReleaseStage::PRIVATE, null, $user);
    }

    public function testAbortReleaseUnlocksDraftAndDeflectsForApprovedReview(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create(['creator_id' => $user->id]);
        $service = app(AssistantService::class);
        $repository = app(AssistantRepository::class);

        $service->release($assistant, AssistantReleaseStage::PRIVATE, null, $user);
        self::assertSame(AssistantLockReason::RELEASE_IN_PREPARATION, $repository->draftLockReason($assistant->id));

        $service->abortRelease($assistant, $user);
        self::assertNull($repository->draftLockReason($assistant->id), 'private abort unlocks the draft');

        // Public path: an approved review gates the release.
        $approved = AssistantFactory::createContentRow($assistant, AssistantReleaseState::APPROVED, AssistantReleaseStage::ORGANIZATIONAL);
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'assistant_version_id' => $approved->id,
            'status' => AssistantReviewStatus::APPROVED,
        ]));

        try {
            $service->abortRelease($assistant, $user);
            self::fail('Expected AssistantReleaseReviewGatedException');
        } catch (AssistantReleaseReviewGatedException) {
            self::assertNotNull($repository->approvedRow($assistant->id));
        }
    }

    public function testAbortReleaseWithoutApprovedRowThrows(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->create(['creator_id' => $user->id]);

        $this->expectException(AssistantReleaseNotInPreparationException::class);
        app(AssistantService::class)->abortRelease($assistant, $user);
    }

    public function testUnpublishLowersStageOnly(): void
    {
        $assistant = Assistant::factory()->released(AssistantReleaseStage::FEDERATED, ['name' => 'Content'])->withDraft()->create();
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::DENIED,
            'message' => 'x',
        ]));

        app(AssistantService::class)->unpublish($assistant);

        $release = $assistant->release()->first();
        self::assertSame(AssistantReleaseStage::PRIVATE, $release->release_stage);
        self::assertSame('Content', $release->name);
        self::assertSame(1, $assistant->draft()->count());
        self::assertSame(1, AssistantReview::query()->where('assistant_id', $assistant->id)->count());
    }

    public function testBlockRejectsCreateAndSubmitButNotEditing(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create();
        $blockService = app(AssistantSubmissionBlockService::class);

        $blockService->block($user, $admin, 'Spam');

        $repository = app(AssistantSubmissionBlockRepository::class);
        self::assertTrue($repository->isBlocked($user));
        self::assertFalse($repository->isBlocked($admin));

        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create(['creator_id' => $user->id]);

        try {
            app(AssistantService::class)->release($assistant, AssistantReleaseStage::PRIVATE, null, $user);
            self::fail('Expected AssistantSubmissionBlockedException');
        } catch (AssistantSubmissionBlockedException $e) {
            self::assertSame('Spam', $e->reason);
        }

        // Editing stays possible: the draft is not locked by a block.
        self::assertNull(app(AssistantRepository::class)->draftLockReason($assistant->id));

        // Lift clears the block; re-block overwrites the reason.
        $blockService->lift($user, $admin);
        self::assertFalse($repository->isBlocked($user));
        self::assertNotNull(AssistantSubmissionBlock::query()->where('user_id', $user->id)->first(), 'row kept after lift');

        $blockService->block($user, $admin, 'Again');
        self::assertTrue($repository->isBlocked($user));
        self::assertSame('Again', $repository->findForUser($user)->reason);
        self::assertNull($repository->findForUser($user)->lifted_at);
    }

    public function testReleaseRejectedWhileDraftLocked(): void
    {
        $user = User::factory()->create();
        $assistant = Assistant::factory()->released(AssistantReleaseStage::PRIVATE)->withDraft()->create(['creator_id' => $user->id]);
        AssistantReview::unguarded(static fn () => AssistantReview::query()->create([
            'assistant_id' => $assistant->id,
            'status' => AssistantReviewStatus::OPEN,
        ]));

        $this->expectException(AssistantDraftLockedException::class);
        app(AssistantService::class)->release($assistant, AssistantReleaseStage::PRIVATE, null, $user);
    }

    public function testRemixClonesReleaseRowIntoNewDraftWithoutFiles(): void
    {
        $creator = User::factory()->create();
        $source = Assistant::factory()->released(AssistantReleaseStage::ORGANIZATIONAL, ['name' => 'Source'])->create(['creator_id' => $creator->id]);
        $source->release()->first()->assistantUserPrompts()->create(['text' => 'Hi']);
        $source->release()->first()->assistantAttachments()->create([
            'user_id' => $creator->id, 'uuid' => 'src-file', 'name' => 'k.pdf', 'type' => 'document', 'mime' => 'application/pdf',
        ]);

        $clone = app(AssistantService::class)->remix($source, $creator);

        self::assertSame($source->id, $clone->remixed_assistant_id);
        $draft = $clone->draft()->first();
        self::assertNotNull($draft);
        self::assertSame('Source', $draft->name);
        self::assertSame(['Hi'], $draft->assistantUserPrompts()->pluck('text')->all());
        self::assertSame(0, $draft->assistantAttachments()->count(), 'knowledge files are not remixed');
    }
}
