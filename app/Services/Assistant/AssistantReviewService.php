<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Models\Assistants\AssistantReview;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Services\Assistant\Events\AssistantReviewApprovedEvent;
use App\Services\Assistant\Events\AssistantReviewCanceledEvent;
use App\Services\Assistant\Events\AssistantReviewDeniedEvent;
use App\Services\Assistant\Events\AssistantReviewOpenedEvent;
use App\Services\Assistant\Exceptions\AssistantDraftMissingException;
use App\Services\Assistant\Exceptions\AssistantReleaseNotInPreparationException;
use App\Services\Assistant\Exceptions\AssistantReviewMessageMissingException;
use App\Services\Assistant\Exceptions\AssistantReviewNotFoundException;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\Repositories\AssistantReviewRepository;
use App\Services\Assistant\StateMachines\AssistantReviewStateMachine;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReviewTransition;
use Carbon\Carbon;
use App\Services\System\Time\CarbonClockInterface;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * @api
 */
#[Singleton]
readonly class AssistantReviewService
{
    public function __construct(
        private AssistantReviewRepository $reviewRepository,
        private AssistantRepository $assistantRepository,
        private AssistantReviewStateMachine $reviewMachine,
        private AssistantReleasePipeline $pipeline,
        private CarbonClockInterface $clock,
        private Dispatcher $events,
    ) {
    }

    public function open(AssistantReview $review, User $reviewer): AssistantReview
    {
        return $this->reviewRepository->transaction(function () use ($review, $reviewer): AssistantReview {
            $locked = $this->lockOrFail($review);

            $this->reviewMachine->definition()->apply($locked, AssistantReviewTransition::OPEN);
            $locked->reviewer_id = $reviewer->id;
            $locked->save();

            $this->reviewRepository->afterCommit(function () use ($locked, $reviewer): void {
                $this->events->dispatch(new AssistantReviewOpenedEvent($locked, $reviewer));
            });

            return $locked;
        });
    }

    public function cancel(AssistantReview $review, User $author): AssistantReview
    {
        return $this->reviewRepository->transaction(function () use ($review): AssistantReview {
            $locked = $this->lockOrFail($review);

            $this->reviewMachine->definition()->apply($locked, AssistantReviewTransition::CANCEL);
            $locked->save();

            $this->reviewRepository->afterCommit(function () use ($locked): void {
                $this->events->dispatch(new AssistantReviewCanceledEvent($locked));
            });

            return $locked;
        });
    }

    public function deny(AssistantReview $review, User $reviewer): AssistantReview
    {
        return $this->reviewRepository->transaction(function () use ($review, $reviewer): AssistantReview {
            $locked = $this->lockOrFail($review);

            if (null === $locked->message || '' === trim($locked->message)) {
                throw AssistantReviewMessageMissingException::forReview($locked->id);
            }

            $this->reviewMachine->definition()->apply($locked, AssistantReviewTransition::DENY);
            $locked->reviewer_id = $reviewer->id;
            $locked->reviewed_at = Carbon::instance($this->clock->now());
            $locked->save();

            $this->reviewRepository->afterCommit(function () use ($locked): void {
                $this->events->dispatch(new AssistantReviewDeniedEvent($locked));
            });

            return $locked;
        });
    }

    public function approve(AssistantReview $review, User $reviewer): AssistantReview
    {
        return $this->reviewRepository->transaction(function () use ($review, $reviewer): AssistantReview {
            $locked = $this->lockOrFail($review);

            $this->reviewMachine->definition()->apply($locked, AssistantReviewTransition::APPROVE);

            $identity = $locked->assistant;
            $source = $locked->assistantVersion ?? $this->assistantRepository->draftRow($identity->id);
            if (null === $source) {
                throw AssistantDraftMissingException::forAssistant($identity->id);
            }

            $targetStage = $locked->requested_release_stage ?? AssistantReleaseStage::ORGANIZATIONAL;
            $approvedRow = $this->pipeline->start($identity, $source, $targetStage);

            $locked->assistant_version_id = $approvedRow->id;
            $locked->reviewer_id = $reviewer->id;
            $locked->reviewed_at = Carbon::instance($this->clock->now());
            $locked->save();

            $this->reviewRepository->afterCommit(function () use ($identity, $locked, $approvedRow): void {
                $this->events->dispatch(new AssistantReviewApprovedEvent($identity, $locked, $approvedRow));
            });

            return $locked;
        });
    }

    /**
     * Reviewer's escape hatch: retracts an approval whose release has not gone
     * live yet, deletes the approved row, and returns the review to in_progress
     * (keeping reviewer_id; draft stays locked).
     */
    public function abort(AssistantReview $review, User $reviewer): AssistantReview
    {
        return $this->reviewRepository->transaction(function () use ($review, $reviewer): AssistantReview {
            $locked = $this->lockOrFail($review);
            $identity = $locked->assistant;

            $approvedRow = $this->assistantRepository->approvedRow($identity->id);
            if (null === $approvedRow) {
                throw AssistantReleaseNotInPreparationException::forAssistant($identity->id);
            }
            // An identity has one prepared row: once this review's release is live,
            // that row is a later submission's — not this review's to take back.
            if ((int) $approvedRow->id !== (int) $locked->assistant_version_id) {
                throw AssistantReleaseNotInPreparationException::forReview((int) $locked->id);
            }

            $this->reviewMachine->definition()->apply($locked, AssistantReviewTransition::ABORT);
            $locked->assistant_version_id = $this->assistantRepository->draftRow($identity->id)?->id;
            $locked->save();

            $this->pipeline->abort($approvedRow, $reviewer);

            return $locked;
        });
    }

    public function setWarning(AssistantVersion $releaseRow, ?string $warning): AssistantVersion
    {
        $releaseRow->warning = null !== $warning && '' !== trim($warning) ? $warning : null;
        $releaseRow->save();

        return $releaseRow;
    }

    private function lockOrFail(AssistantReview $review): AssistantReview
    {
        $locked = $this->reviewRepository->lockForUpdate($review);
        if (null === $locked) {
            throw AssistantReviewNotFoundException::duringDecision();
        }

        return $locked;
    }
}
