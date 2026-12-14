<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

final class AssistantReleaseIllegalTransitionException extends AssistantUnprocessableException
{
    public function __construct(
        public readonly string $transition,
        public readonly string $currentState,
        /** @var list<string> */
        public readonly array $allowed,
        string $message = '',
    ) {
        parent::__construct($message);
    }

    /** @param list<string> $allowed */
    public static function forIllegalTransition(string $transition, string $currentState, array $allowed): self
    {
        return new self(
            $transition,
            $currentState,
            $allowed,
            \sprintf(
                'Release transition "%s" is illegal from state "%s". Allowed transitions: %s.',
                $transition,
                $currentState,
                [] === $allowed ? 'none' : implode(', ', $allowed),
            ),
        );
    }
}
