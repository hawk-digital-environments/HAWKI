<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use RuntimeException;

final class AssistantReleaseIllegalTransitionException extends RuntimeException implements AssistantExceptionInterface
{
    /**
     * @param list<string> $allowed
     */
    public function __construct(
        public readonly string $transition,
        public readonly string $currentState,
        public readonly array $allowed,
        string $message = '',
    ) {
        parent::__construct($message);
    }

    /**
     * @param list<string> $allowed
     */
    public static function forIllegalTransition(string $transition, string $currentState, array $allowed): static
    {
        return new static(
            $transition,
            $currentState,
            $allowed,
            \sprintf(
                'Release transition "%s" is illegal from release_state "%s". Allowed transitions: %s.',
                $transition,
                $currentState,
                [] === $allowed ? 'none' : implode(', ', $allowed),
            ),
        );
    }
}
