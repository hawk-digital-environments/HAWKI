<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Models\Assistants\Assistant;
use App\Models\Assistants\AssistantVersion;
use App\Models\User;
use App\Services\Assistant\Events\AssistantReleaseAbortedEvent;
use App\Services\Assistant\Events\AssistantReleasePipelineStartedEvent;
use App\Services\Assistant\Events\AssistantReleasePublishedEvent;
use App\Services\Assistant\Repositories\AssistantDraftRepository;
use App\Services\Assistant\Repositories\AssistantRepository;
use App\Services\Assistant\StateMachines\AssistantReleaseStateMachine;
use App\Services\Assistant\Values\AssistantReleaseStage;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\System\Time\CarbonClockInterface;
use Carbon\Carbon;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * @api
 */
#[Singleton]
readonly class AssistantReleasePipeline
{
    public function __construct(
        private AssistantRepository $assistantRepository,
        private AssistantDraftRepository $draftRepository,
        private AssistantReleaseStateMachine $releaseMachine,
        private CarbonClockInterface $clock,
        private Dispatcher $events,
    ) {
    }

    public function start(
        Assistant $identity,
        AssistantVersion $source,
        AssistantReleaseStage $target,
    ): AssistantVersion {
        return $this->draftRepository->transaction(function () use ($identity, $source, $target): AssistantVersion {
            $approved = $this->draftRepository->cloneRow(
                $source,
                AssistantReleaseState::APPROVED,
                $target,
                $source->release_note,
            );
            $attachmentCopies = $this->draftRepository->cloneChildren($source, $approved);

            $this->draftRepository->afterCommit(function () use ($identity, $approved, $attachmentCopies): void {
                $this->events->dispatch(new AssistantReleasePipelineStartedEvent($identity, $approved, $attachmentCopies));
            });

            return $approved;
        });
    }

    public function swap(AssistantVersion $approved): void
    {
        $this->draftRepository->transaction(function () use ($approved): void {
            $identity = $approved->assistant;
            $lockedIdentity = $this->assistantRepository->lockForUpdate($identity) ?? $identity;
            $oldRelease = $this->assistantRepository->releaseRow($lockedIdentity->id);

            if (null !== $oldRelease) {
                $this->draftRepository->deleteCascade($oldRelease);
            }

            $this->releaseMachine->definition()->apply($approved, 'release');
            $approved->published_at = Carbon::instance($this->clock->now());
            $approved->save();

            // Rolling counter: max + 1 on both draft and release rows.
            $next = $this->assistantRepository->maxVersion($lockedIdentity->id) + 1;
            $this->assistantRepository->syncVersion(
                $lockedIdentity->id,
                $next,
                [AssistantReleaseState::DRAFT, AssistantReleaseState::RELEASE],
            );

            $this->draftRepository->afterCommit(function () use ($approved): void {
                $this->events->dispatch(new AssistantReleasePublishedEvent($approved));
            });
        });
    }

    public function abort(AssistantVersion $approved, ?User $actor = null): void
    {
        $this->draftRepository->transaction(function () use ($approved, $actor): void {
            $identity = $approved->assistant;
            $abortedId = $approved->id;

            $this->draftRepository->deleteCascade($approved);

            $this->draftRepository->afterCommit(function () use ($identity, $abortedId, $actor): void {
                $this->events->dispatch(new AssistantReleaseAbortedEvent($identity, $abortedId, $actor));
            });
        });
    }
}
