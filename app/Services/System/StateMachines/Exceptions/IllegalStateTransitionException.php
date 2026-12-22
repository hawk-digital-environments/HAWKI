<?php

declare(strict_types=1);

namespace App\Services\System\StateMachines\Exceptions;

use RuntimeException;

/**
 * @api
 *
 * @phpstan-consistent-constructor
 */
class IllegalStateTransitionException extends RuntimeException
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
                'Transition "%s" is illegal from state "%s". Allowed transitions: %s.',
                $transition,
                $currentState,
                [] === $allowed ? 'none' : implode(', ', $allowed),
            ),
        );
    }
}
