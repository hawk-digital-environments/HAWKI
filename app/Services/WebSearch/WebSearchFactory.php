<?php

declare(strict_types=1);

namespace App\Services\WebSearch;

use App\Services\WebSearch\Contracts\WebSearchInterface;
use Illuminate\Container\Attributes\Config;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Container\Container;

/**
 * Builds the search provider registered under a service key of `web_search.services`.
 *
 * Providers are created on demand, so a missing or unknown provider only matters when a search
 * is actually run. Returns null for keys that are unknown or whose `class` does not implement
 * {@see WebSearchInterface}; turning that into an error is up to the caller.
 */
#[Singleton]
readonly class WebSearchFactory
{
    /**
     * @param array<string, array{class?: mixed}> $services
     */
    public function __construct(
        private readonly Container $container,
        #[Config('web_search.services')]
        private readonly array $services,
    ) {
    }

    public function create(string $provider): WebSearchInterface|null
    {
        $class = $this->services[$provider]['class'] ?? null;
        if (!is_string($class) || !is_subclass_of($class, WebSearchInterface::class)) {
            return null;
        }

        return $this->container->make($class);
    }
}
