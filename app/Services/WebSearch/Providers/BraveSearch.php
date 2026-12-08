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
 * @see https://api-dashboard.search.brave.com/api-reference/web/search/get
 */
class BraveSearch implements WebSearchInterface
{
    public function __construct(
        private readonly HttpFactory $http,
        #[Config('web_search.services.brave.api_key')]
        private readonly string $apiKey,
        #[Config('web_search.services.brave.api_url')]
        private readonly string $apiUrl,
    ) {
    }

    public function search(string $query, int $maxResults = 5): WebSearchResponse
    {
        $apiKey = trim($this->apiKey);
        $apiUrl = trim($this->apiUrl);
        if ($apiKey === '' || $apiUrl === '') {
            throw WebSearchFailedException::missingConfiguration('Brave');
        }

        try {
            $data = $this->http->acceptJson()
                ->withHeaders(['X-Subscription-Token' => $apiKey])
                ->get($apiUrl, [
                    'q' => $query,
                    'count' => $maxResults,
                ])
                ->throw()
                ->json();
        } catch (\Throwable $exception) {
            throw WebSearchFailedException::connectionFailed('Brave', $exception);
        }

        $results = [];
        foreach ($data['web']['results'] ?? [] as $item) {
            if (!is_array($item) || empty($item['url'])) {
                continue;
            }

            // Brave highlights matches with inline <strong> tags.
            $results[] = new WebSearchResult(
                title: strip_tags((string)($item['title'] ?? '')),
                url: (string)$item['url'],
                content: strip_tags((string)($item['description'] ?? '')),
            );
        }

        return new WebSearchResponse($query, $results);
    }
}
