<?php

declare(strict_types=1);

namespace App\Services\System\StateMachines\Values;

use BackedEnum;

/**
 * @api
 */
class Transition
{
    public function __construct(
        public readonly string $name,
        public readonly BackedEnum $from,
        public readonly BackedEnum $to,
    ) {
    }
}
