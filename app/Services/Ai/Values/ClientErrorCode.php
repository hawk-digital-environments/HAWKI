<?php

declare(strict_types=1);

namespace App\Services\Ai\Values;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;

/**
 * Client-facing failure code of an Ai error: the frontend translates the code,
 * the fallback message serves clients that do not know it. Neither may carry
 * internal detail — that lives in the exception message, for the log only.
 */
enum ClientErrorCode: string
{
    case ToolUnavailable = 'TOOL_UNAVAILABLE';
    case ModelUnavailable = 'MODEL_UNAVAILABLE';
    case ProviderUnreachable = 'PROVIDER_UNREACHABLE';
    case ProviderBusy = 'PROVIDER_BUSY';
    case GenerationFailed = 'GENERATION_FAILED';

    public function fallbackMessage(): string
    {
        return match ($this) {
            self::ToolUnavailable => 'The selected tool is currently unavailable.',
            self::ModelUnavailable => 'The selected model is no longer available.',
            self::ProviderUnreachable, self::GenerationFailed => 'There was an error while sending your request to the AI agent. Please try again later.',
            self::ProviderBusy => 'The AI provider is busy. Please try again in a moment.',
        };
    }

    /**
     * Classifies a failed run by the first recognizable cause in the exception
     * chain, so exceptions wrapped by the agent layer still map to the
     * underlying provider problem.
     */
    public static function fromThrowable(\Throwable $e): self
    {
        do {
            $code = match (true) {
                $e instanceof RateLimitedException,
                $e instanceof ProviderOverloadedException => self::ProviderBusy,

                $e instanceof ConnectionException => self::ProviderUnreachable,

                $e instanceof RequestException => match (true) {
                    $e->response->tooManyRequests() => self::ProviderBusy,
                    $e->response->serverError() => self::ProviderUnreachable,
                    default => self::GenerationFailed,
                },

                default => null,
            };

            if ($code !== null) {
                return $code;
            }
        } while ($e = $e->getPrevious());

        return self::GenerationFailed;
    }
}
