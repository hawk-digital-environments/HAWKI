<?php

declare(strict_types=1);

namespace App\Services\WebSearch\Providers;

use App\Services\WebSearch\Contracts\WebSearchInterface;
use App\Services\WebSearch\Exceptions\WebSearchFailedException;
use App\Services\WebSearch\Values\WebSearchResponse;
use App\Services\WebSearch\Values\WebSearchResult;
use Illuminate\Container\Attributes\Config;
use Illuminate\Http\Client\Factory as HttpFactory;

/**
 * Staan web search. With `extra_snippets` enabled ("Web Search for AI") Staan fetches every result
 * page, splits it into chunks, reranks the chunks against the query and returns the best passages
 * per result, ordered by relevance. Those passages become the result content; without them, or
 * when a page could not be fetched, the plain SERP snippet is used.
 *
 * @see https://docs.staan.ai/docs/web-search
 * @see https://docs.staan.ai/docs/web-for-ai
 */
class StaanSearch implements WebSearchInterface
{
    /** Staan rejects longer queries with HTTP 400. */
    private const MAX_QUERY_LENGTH = 400;

    /** Passages per result: 3 keeps the tool result at a few thousand tokens for 5 results. */
    private const MAX_SNIPPETS = 3;

    /** Staan's recommended baseline; its default of 0.1 lets weakly related passages through. */
    private const MIN_SCORE = 0.2;

    /** Staan recommends a client timeout of 8–10 s with enrichment, since it fetches every page. */
    private const TIMEOUT_ENRICHED = 10;
    private const TIMEOUT_PLAIN = 5;

    public function __construct(
        private readonly HttpFactory $http,
        #[Config('web_search.services.staan.api_key')]
        private readonly string $apiKey,
        #[Config('web_search.services.staan.api_url')]
        private readonly string $apiUrl,
        #[Config('web_search.services.staan.market')]
        private readonly string $market,
        #[Config('web_search.services.staan.extra_snippets')]
        private readonly bool $extraSnippets,
    ) {
    }

    public function search(string $query, int $maxResults = 5): WebSearchResponse
    {
        $apiKey = trim($this->apiKey);
        $apiUrl = trim($this->apiUrl);
        if ($apiKey === '' || $apiUrl === '') {
            throw WebSearchFailedException::missingConfiguration('Staan');
        }

        $payload = ['q' => mb_substr($query, 0, self::MAX_QUERY_LENGTH)];
        $market = trim($this->market);
        if ($market !== '') {
            $payload['market'] = $market;
        }
        if ($this->extraSnippets) {
            $payload['extra_snippets'] = true;
            $payload['max_snippets'] = self::MAX_SNIPPETS;
            $payload['min_score'] = self::MIN_SCORE;
        }

        try {
            $data = $this->http->acceptJson()
                ->withToken($apiKey)
                ->timeout($this->extraSnippets ? self::TIMEOUT_ENRICHED : self::TIMEOUT_PLAIN)
                ->post($apiUrl, $payload)
                ->throw()
                ->json();
        } catch (\Throwable $exception) {
            throw WebSearchFailedException::connectionFailed('Staan', $exception);
        }

        // Staan always returns 10 results (no count parameter); with enrichment they are already
        // reranked, so the first ones are the most relevant.
        $results = [];
        foreach ($data['web']['results'] ?? [] as $item) {
            if (count($results) >= $maxResults) {
                break;
            }
            if (!is_array($item) || empty($item['url'])) {
                continue;
            }

            $results[] = new WebSearchResult(
                title: (string)($item['title'] ?? ''),
                url: (string)$item['url'],
                content: $this->content($item),
            );
        }
        return new WebSearchResponse($query, $results);
    }

    private function content(array $item): string
    {
        $chunks = [];
        foreach ($item['extra_snippets'] ?? [] as $snippet) {
            $chunk = is_array($snippet) ? trim((string)($snippet['chunk'] ?? '')) : '';
            if ($chunk !== '') {
                $chunks[] = $chunk;
            }
        }
        return $chunks !== [] ? implode("\n\n", $chunks) : (string)($item['snippet'] ?? '');
    }
}
