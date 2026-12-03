<?php

declare(strict_types=1);

namespace App\Services\Ai\Values;

/**
 * Client-facing failure code of an Ai error: the frontend translates the code,
 * the fallback message serves clients that do not know it. Neither may carry
 * internal detail — that lives in the exception message, for the log only.
 */
enum ClientErrorCode: string
{
    case ToolUnavailable = 'TOOL_UNAVAILABLE';
    case ModelUnavailable = 'MODEL_UNAVAILABLE';

    public function fallbackMessage(): string
    {
        return match ($this) {
            self::ToolUnavailable => 'The selected tool is currently unavailable.',
            self::ModelUnavailable => 'The selected model is no longer available.',
        };
    }
}
