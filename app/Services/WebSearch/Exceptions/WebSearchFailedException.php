<?php

declare(strict_types=1);

namespace App\Services\WebSearch\Exceptions;

use Illuminate\Http\Client\RequestException;

class WebSearchFailedException extends \RuntimeException implements WebSearchExceptionInterface
{
    private function __construct(string $reason, ?\Throwable $previous = null)
    {
        parent::__construct("WebSearch failed: $reason", 500, $previous);
    }

    public static function missingConfiguration(string $provider): self
    {
        return new self("{$provider} web search configuration is missing.");
    }

    public static function invalidConfiguration(string $provider, string $detail): self
    {
        return new self("{$provider} web search configuration is invalid: {$detail}");
    }

    public static function connectionFailed(string $provider, \Throwable $previous): self
    {
        return new self("{$provider} connection error: " . $previous->getMessage(), $previous);
    }

    public static function searxngJsonFormatDisabled(\Throwable $previous): self
    {
        return new self(
            'SearXNG refused the request (403): enable "json" in search.formats of the instance\'s settings.yml.',
            $previous
        );
    }

    public static function noDefaultProvider(): self
    {
        return new self('No web search provider is configured (set WEB_SEARCH_PROVIDER).');
    }

    public static function invalidDefaultProvider(string $provider): self
    {
        return new self("Invalid default web search provider '{$provider}'.");
    }

    public static function invalidFallbackProvider(string $provider): self
    {
        return new self("Invalid fallback web search provider '{$provider}'.");
    }

    public static function primaryAndFallbackFailed(\Throwable $primary, \Throwable $fallback): self
    {
        return new self(
            "default and fallback provider failed: {$primary->getMessage()} | {$fallback->getMessage()}",
            $fallback
        );
    }

    /**
     * The HTTP status code the provider answered with, when the failure was caused by an error
     * response; null otherwise (transport error, missing configuration, ...).
     */
    public function httpStatus(): int|null
    {
        $previous = $this->getPrevious();

        return $previous instanceof RequestException ? $previous->response->status() : null;
    }
}
