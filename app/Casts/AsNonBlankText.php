<?php

declare(strict_types=1);

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Free text whose blank value is no value: stored as NULL instead of an
 * empty or whitespace-only string, so "is there a text?" is a null check.
 */
class AsNonBlankText implements CastsAttributes
{
    /**
     * @inheritDoc
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }

    /**
     * @inheritDoc
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return \is_string($value) && '' !== trim($value) ? $value : null;
    }
}
