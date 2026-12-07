<?php

declare(strict_types=1);

namespace App\Services\WebSearch;

use App\Services\WebSearch\Contracts\WebSearchInterface;
use App\Services\WebSearch\Exceptions\WebSearchExceptionInterface;
use App\Services\WebSearch\Exceptions\WebSearchFailedException;
use App\Services\WebSearch\Values\WebSearchResponse;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\RequestException;
use Psr\Log\LoggerInterface;

/**
 * Entry point for web searches: runs the search with the provider selected by `web_search.default`
 * and, when it fails (outage, rate limit, invalid credentials), retries it once with
 * `web_search.fallback`. An empty result set is a valid answer and is not retried.
 *
 * Providers are the {@see WebSearchInterface} classes registered under `web_search.services`. They are
 * resolved per search, so a missing or unknown provider surfaces as a tool error instead of breaking
 * tool loading.
 */
class WebSearchService
{
    public function __construct(
        private readonly Container        $container,
        private readonly ConfigRepository $config,
        private readonly LoggerInterface  $logger,
    ) {
    }

    public function search(string $query, int $maxResults = 5): WebSearchResponse
    {
        $primaryName = $this->configuredName('default') ?? throw WebSearchFailedException::noDefaultProvider();
        $primary = $this->resolve($primaryName) ?? throw WebSearchFailedException::invalidDefaultProvider($primaryName);

        $fallbackName = $this->configuredName('fallback');
        if ($fallbackName === null || $fallbackName === $primaryName) {
            return $primary->search($query, $maxResults);
        }
        $fallback = $this->resolve($fallbackName) ?? throw WebSearchFailedException::invalidFallbackProvider($fallbackName);

        try {
            return $primary->search($query, $maxResults);
        } catch (WebSearchExceptionInterface $primaryFailure) {
            // The exception message may contain the request url and thereby the query, so it is not logged.
            $this->logger->warning('Web search provider failed, using the fallback provider', [
                'provider' => $primaryName,
                'fallback' => $fallbackName,
                'status' => $this->statusOf($primaryFailure),
            ]);
        }

        try {
            return $fallback->search($query, $maxResults);
        } catch (WebSearchExceptionInterface $fallbackFailure) {
            throw WebSearchFailedException::primaryAndFallbackFailed($primaryFailure, $fallbackFailure);
        }
    }

    private function configuredName(string $key): string|null
    {
        $name = trim((string)$this->config->get("web_search.$key", ''));

        return $name === '' ? null : $name;
    }

    private function resolve(string $name): WebSearchInterface|null
    {
        $class = $this->config->get("web_search.services.$name.class");
        if (!is_string($class) || !is_subclass_of($class, WebSearchInterface::class)) {
            return null;
        }

        return $this->container->make($class);
    }

    private function statusOf(\Throwable $exception): int|string
    {
        $previous = $exception->getPrevious();
        if ($previous instanceof RequestException) {
            return $previous->response->status();
        }

        return $previous === null ? 'not configured' : get_debug_type($previous);
    }
}
