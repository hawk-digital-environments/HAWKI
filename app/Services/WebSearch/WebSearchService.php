<?php

declare(strict_types=1);

namespace App\Services\WebSearch;

use App\Services\WebSearch\Exceptions\WebSearchExceptionInterface;
use App\Services\WebSearch\Exceptions\WebSearchFailedException;
use App\Services\WebSearch\Values\WebSearchResponse;
use Illuminate\Container\Attributes\Config;
use Illuminate\Container\Attributes\Singleton;
use Psr\Log\LoggerInterface;

/**
 * @api
 *
 * Entry point for web searches: runs the search with the provider selected by `web_search.default`
 * and, when it fails (outage, rate limit, invalid credentials), retries it once with
 * `web_search.fallback`. An empty result set is a valid answer and is not retried.
 *
 * Providers are resolved per search through the {@see WebSearchFactory}, so a missing or unknown
 * provider surfaces as a tool error instead of breaking tool loading.
 */
#[Singleton]
class WebSearchService
{
    public function __construct(
        #[Config('web_search.default')]
        private readonly string $default,
        #[Config('web_search.fallback')]
        private readonly string $fallback,
        private readonly WebSearchFactory $providers,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function search(string $query, int $maxResults = 5): WebSearchResponse
    {
        $primaryName = $this->name($this->default) ?? throw WebSearchFailedException::noDefaultProvider();
        $primary = $this->providers->create($primaryName)
            ?? throw WebSearchFailedException::invalidDefaultProvider($primaryName);

        $fallbackName = $this->name($this->fallback);
        if ($fallbackName === null || $fallbackName === $primaryName) {
            return $primary->search($query, $maxResults);
        }
        $fallback = $this->providers->create($fallbackName)
            ?? throw WebSearchFailedException::invalidFallbackProvider($fallbackName);

        try {
            return $primary->search($query, $maxResults);
        } catch (WebSearchExceptionInterface $primaryFailure) {
            // The exception message may contain the request url and thereby the query,
            // so only the status code and the type of the cause are logged.
            $cause = $primaryFailure->getPrevious();
            $this->logger->warning('Web search provider failed, using the fallback provider', [
                'provider' => $primaryName,
                'fallback' => $fallbackName,
                'status' => $primaryFailure instanceof WebSearchFailedException ? $primaryFailure->httpStatus() : null,
                'cause' => $cause === null ? 'not configured' : get_debug_type($cause),
            ]);
        }

        try {
            return $fallback->search($query, $maxResults);
        } catch (WebSearchExceptionInterface $fallbackFailure) {
            throw WebSearchFailedException::primaryAndFallbackFailed($primaryFailure, $fallbackFailure);
        }
    }

    private function name(string $configured): string|null
    {
        $name = trim($configured);

        return $name === '' ? null : $name;
    }
}
