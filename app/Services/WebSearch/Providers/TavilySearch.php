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
 * @see https://docs.tavily.com/documentation/api-reference/endpoint/search
 */
class TavilySearch implements WebSearchInterface
{
    public function __construct(
        private readonly HttpFactory $http,
        #[Config('web_search.services.tavily.api_key')]
        private readonly string $apiKey,
        #[Config('web_search.services.tavily.api_url')]
        private readonly string $apiUrl,
    ) {
    }

    public function search(string $query, int $maxResults = 5): WebSearchResponse
    {
        $apiKey = trim($this->apiKey);
        $apiUrl = trim($this->apiUrl);
        if ($apiKey === '' || $apiUrl === '') {
            throw WebSearchFailedException::missingConfiguration('Tavily');
        }

        try {
            $data = $this->http->acceptJson()
                ->withToken($apiKey)
                ->post($apiUrl, [
                    'query' => $query,
                    'max_results' => $maxResults,
                    'search_depth' => 'advanced',
                ])
                ->throw()
                ->json();
        } catch (\Throwable $exception) {
            throw WebSearchFailedException::connectionFailed('Tavily', $exception);
        }

        $results = [];
        foreach ($data['results'] ?? [] as $item) {
            if (!is_array($item) || empty($item['url'])) {
                continue;
            }

            $results[] = new WebSearchResult(
                title: (string)($item['title'] ?? ''),
                url: (string)$item['url'],
                content: (string)($item['content'] ?? ''),
            );
        }

        return new WebSearchResponse($query, $results);
    }
}
