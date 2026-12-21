<?php

declare(strict_types=1);

namespace App\Services\System\StateMachines;

use App\Services\System\StateMachines\Exceptions\IllegalStateTransitionException;
use App\Services\System\StateMachines\Values\Transition;
use BackedEnum;
use InvalidArgumentException;
use LogicException;

/**
 * Standalone, persistence-free state machine definition over a backed enum property.
 *
 * @api
 */
class StateMachineDefinition
{
    /** @var array<string, BackedEnum> */
    private array $states = [];

    private ?BackedEnum $default = null;

    /** @var list<Transition> */
    private array $transitions = [];

    /** @var class-string<\Throwable> */
    private string $illegalExceptionClass = IllegalStateTransitionException::class;

    /**
     * @api
     */
    public function __construct(
        public readonly string $property,
    ) {
    }

    /**
     * @api
     */
    public function state(BackedEnum $state): self
    {
        $this->states[(string) $state->value] = $state;

        return $this;
    }

    /**
     * @api
     */
    public function default(BackedEnum $state): self
    {
        $this->state($state);
        $this->default = $state;

        return $this;
    }

    /**
     * @api
     *
     * @param string|BackedEnum $name
     */
    public function transition(string|BackedEnum $name, BackedEnum $from, BackedEnum $to): self
    {
        $this->state($from);
        $this->state($to);
        $this->transitions[] = new Transition(self::nameOf($name), $from, $to);

        return $this;
    }

    /**
     * @api
     *
     * @param class-string<\Throwable> $exceptionClass
     */
    public function throwsOnIllegal(string $exceptionClass): self
    {
        if (!method_exists($exceptionClass, 'forIllegalTransition')) {
            throw new InvalidArgumentException(\sprintf(
                'Exception class "%s" must implement static forIllegalTransition(string $transition, string $currentState, array $allowed): static.',
                $exceptionClass,
            ));
        }

        $this->illegalExceptionClass = $exceptionClass;

        return $this;
    }

    /**
     * @api
     */
    public function defaultState(): BackedEnum
    {
        if (null === $this->default) {
            throw new LogicException(\sprintf('State machine for property "%s" has no default state declared.', $this->property));
        }

        return $this->default;
    }

    /**
     * @api
     */
    public function readState(object $subject): BackedEnum
    {
        $property = $this->property;
        $value = $subject->{$property};

        if (!$value instanceof BackedEnum) {
            throw new LogicException(\sprintf(
                'Property "%s" on %s must resolve to a BackedEnum, got %s.',
                $property,
                $subject::class,
                get_debug_type($value),
            ));
        }

        return $value;
    }

    /**
     * @api
     *
     * @return list<string>
     */
    public function allowedTransitions(?BackedEnum $fromState = null): array
    {
        $names = [];
        foreach ($this->transitions as $transition) {
            if (null !== $fromState && $transition->from !== $fromState) {
                continue;
            }
            if (!\in_array($transition->name, $names, true)) {
                $names[] = $transition->name;
            }
        }

        return $names;
    }

    /**
     * Checks transition legality against the declared graph and writes the new
     * enum value onto the subject without persisting it.
     *
     * @api
     *
     * @param string|BackedEnum $name
     */
    public function apply(object $subject, string|BackedEnum $name): BackedEnum
    {
        $current = $this->readState($subject);
        $name = self::nameOf($name);

        foreach ($this->transitions as $transition) {
            if ($transition->name === $name && $transition->from === $current) {
                $property = $this->property;
                $subject->{$property} = $transition->to;

                return $transition->to;
            }
        }

        $allowed = $this->allowedTransitions($current);
        /** @var callable(string, string, list<string>): \Throwable $factory */
        $factory = [$this->illegalExceptionClass, 'forIllegalTransition'];

        throw $factory($name, (string) $current->value, $allowed);
    }

    private static function nameOf(string|BackedEnum $name): string
    {
        return $name instanceof BackedEnum ? (string) $name->value : $name;
    }
}
