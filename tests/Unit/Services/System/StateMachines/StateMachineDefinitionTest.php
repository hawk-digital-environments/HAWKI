<?php

declare(strict_types=1);

namespace Tests\Unit\Services\System\StateMachines;

use App\Services\Assistant\Exceptions\AssistantReleaseIllegalTransitionException;
use App\Services\Assistant\Exceptions\AssistantReviewIllegalTransitionException;
use App\Services\Assistant\StateMachines\AssistantReleaseStateMachine;
use App\Services\Assistant\StateMachines\AssistantReviewStateMachine;
use App\Services\Assistant\Values\AssistantReleaseState;
use App\Services\Assistant\Values\AssistantReviewStatus;
use App\Services\Assistant\Values\AssistantReviewTransition;
use App\Services\System\StateMachines\Exceptions\IllegalStateTransitionException;
use App\Services\System\StateMachines\StateMachineDefinition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(StateMachineDefinition::class)]
#[CoversClass(AssistantReviewStateMachine::class)]
#[CoversClass(AssistantReleaseStateMachine::class)]
final class StateMachineDefinitionTest extends TestCase
{
    public function testGenericMachineThrowsDefaultExceptionOnIllegalTransition(): void
    {
        $machine = (new StateMachineDefinition('status'))
            ->state(AssistantReleaseState::DRAFT)
            ->state(AssistantReleaseState::RELEASE)
            ->default(AssistantReleaseState::DRAFT)
            ->transition('publish', AssistantReleaseState::DRAFT, AssistantReleaseState::RELEASE);

        $subject = (object) ['status' => AssistantReleaseState::RELEASE];

        $this->expectException(IllegalStateTransitionException::class);
        $machine->apply($subject, 'publish');
    }

    public function testTransitionsMayBeNamedByEnumMembers(): void
    {
        $machine = (new StateMachineDefinition('status'))
            ->state(AssistantReviewStatus::OPEN)
            ->state(AssistantReviewStatus::IN_PROGRESS)
            ->transition(AssistantReviewTransition::OPEN, AssistantReviewStatus::OPEN, AssistantReviewStatus::IN_PROGRESS);

        $subject = (object) ['status' => AssistantReviewStatus::OPEN];

        self::assertSame(AssistantReviewStatus::IN_PROGRESS, $machine->apply($subject, AssistantReviewTransition::OPEN));
        self::assertSame(['open'], $machine->allowedTransitions());
    }

    public function testReviewMachineDefaultsAndAllowedTransitions(): void
    {
        $def = (new AssistantReviewStateMachine())->definition();

        self::assertSame(AssistantReviewStatus::OPEN, $def->defaultState());
        self::assertSame(['open', 'approve', 'deny', 'cancel', 'abort'], $def->allowedTransitions());
        self::assertSame(['open', 'cancel'], $def->allowedTransitions(AssistantReviewStatus::OPEN));
        self::assertSame(['approve', 'deny'], $def->allowedTransitions(AssistantReviewStatus::IN_PROGRESS));
        self::assertSame(['abort'], $def->allowedTransitions(AssistantReviewStatus::APPROVED));
        self::assertSame([], $def->allowedTransitions(AssistantReviewStatus::DENIED));
        self::assertSame([], $def->allowedTransitions(AssistantReviewStatus::CANCELED));
    }

    /**
     * @return iterable<string, array{AssistantReviewStatus, string, AssistantReviewStatus}>
     */
    public static function legalReviewTransitionsProvider(): iterable
    {
        yield 'open: open -> in_progress' => [AssistantReviewStatus::OPEN, 'open', AssistantReviewStatus::IN_PROGRESS];
        yield 'cancel: open -> canceled' => [AssistantReviewStatus::OPEN, 'cancel', AssistantReviewStatus::CANCELED];
        yield 'approve: in_progress -> approved' => [AssistantReviewStatus::IN_PROGRESS, 'approve', AssistantReviewStatus::APPROVED];
        yield 'deny: in_progress -> denied' => [AssistantReviewStatus::IN_PROGRESS, 'deny', AssistantReviewStatus::DENIED];
        yield 'abort: approved -> in_progress' => [AssistantReviewStatus::APPROVED, 'abort', AssistantReviewStatus::IN_PROGRESS];
    }

    #[DataProvider('legalReviewTransitionsProvider')]
    public function testReviewMachineAppliesLegalTransitions(
        AssistantReviewStatus $from,
        string $transition,
        AssistantReviewStatus $expectedTo,
    ): void {
        $def = (new AssistantReviewStateMachine())->definition();
        $subject = (object) ['status' => $from];

        $result = $def->apply($subject, $transition);

        self::assertSame($expectedTo, $result);
        self::assertSame($expectedTo, $subject->status);
    }

    public function testReviewMachineRejectsEveryIllegalPair(): void
    {
        $def = (new AssistantReviewStateMachine())->definition();
        $legal = [
            'open:open',
            'open:cancel',
            'in_progress:approve',
            'in_progress:deny',
            'approved:abort',
        ];
        $transitions = ['open', 'approve', 'deny', 'cancel', 'abort', 'unknown'];

        foreach (AssistantReviewStatus::cases() as $status) {
            foreach ($transitions as $transition) {
                if (\in_array("{$status->value}:{$transition}", $legal, true)) {
                    continue;
                }

                $subject = (object) ['status' => $status];
                try {
                    $def->apply($subject, $transition);
                    self::fail("Expected AssistantReviewIllegalTransitionException for {$status->value} -> {$transition}");
                } catch (AssistantReviewIllegalTransitionException $e) {
                    self::assertSame($transition, $e->transition);
                    self::assertSame($status->value, $e->currentState);
                    self::assertSame($status, $subject->status);
                }
            }
        }
    }

    public function testReleaseMachineDefaultsAndTransitions(): void
    {
        $def = (new AssistantReleaseStateMachine())->definition();

        self::assertSame(AssistantReleaseState::DRAFT, $def->defaultState());
        self::assertSame(['release'], $def->allowedTransitions());

        $subject = (object) ['release_state' => AssistantReleaseState::APPROVED];
        $result = $def->apply($subject, 'release');

        self::assertSame(AssistantReleaseState::RELEASE, $result);
        self::assertSame(AssistantReleaseState::RELEASE, $subject->release_state);

        foreach ([AssistantReleaseState::DRAFT, AssistantReleaseState::RELEASE] as $illegalFrom) {
            $badSubject = (object) ['release_state' => $illegalFrom];
            try {
                $def->apply($badSubject, 'release');
                self::fail("Expected AssistantReleaseIllegalTransitionException from {$illegalFrom->value}");
            } catch (AssistantReleaseIllegalTransitionException $e) {
                self::assertSame('release', $e->transition);
                self::assertSame($illegalFrom->value, $e->currentState);
                self::assertSame([], $e->allowed);
            }
        }
    }
}
