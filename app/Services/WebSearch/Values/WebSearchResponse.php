<?php

declare(strict_types=1);

namespace App\Services\WebSearch\Values;

/**
 * Normalized result set of a web search. It holds the same fields for every provider, so the
 * model's context does not depend on which provider is configured.
 */
readonly class WebSearchResponse implements \JsonSerializable
{
    /**
     * @param list<WebSearchResult> $results
     */
    public function __construct(
        public string $query,
        public array $results,
    ) {
    }

    public function jsonSerialize(): array
    {
        return [
            'query' => $this->query,
            'results' => $this->results,
        ];
    }
}
