<?php

declare(strict_types=1);

namespace App\Services\WebSearch\Implementations;

use App\Services\WebSearch\Contracts\WebSearchInterface;
use App\Services\WebSearch\Exceptions\WebSearchFailedException;
use App\Services\WebSearch\Values\WebSearchResponse;
use App\Services\WebSearch\Values\WebSearchResult;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\RequestException;

/**
 * Self-hosted metasearch. The instance must allow the JSON format (`search.formats` in its
 * settings.yml), and with the limiter enabled the HAWKI server's IP must be in `pass_ip`.
 *
 * @see https://docs.searxng.org/dev/search_api.html
 */
class SearxngSearch implements WebSearchInterface
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly ConfigRepository $config,
    ) {
    }

    public function search(string $query, int $maxResults = 5): WebSearchResponse
    {
        $apiUrl = trim((string)$this->config->get('web_search.services.searxng.api_url', ''));
        if ($apiUrl === '') {
            throw WebSearchFailedException::missingConfiguration('SearXNG');
        }

        try {
            $data = $this->http->timeout(20)
                ->acceptJson()
                ->get($apiUrl, [
                    'q' => $query,
                    'format' => 'json',
                ])
                ->throw()
                ->json();
        } catch (RequestException $exception) {
            if ($exception->response->status() === 403) {
                throw WebSearchFailedException::searxngJsonFormatDisabled($exception);
            }
            throw WebSearchFailedException::connectionFailed('SearXNG', $exception);
        } catch (\Throwable $exception) {
            throw WebSearchFailedException::connectionFailed('SearXNG', $exception);
        }

        // SearXNG has no result-count parameter, so the list is cut down here.
        $results = [];
        foreach ($data['results'] ?? [] as $item) {
            if (count($results) >= $maxResults) {
                break;
            }
            if (!is_array($item) || empty($item['url'])) {
                continue;
            }

            // Snippets come unchanged from the upstream engines and may contain markup.
            $results[] = new WebSearchResult(
                title: strip_tags((string)($item['title'] ?? '')),
                url: (string)$item['url'],
                content: strip_tags((string)($item['content'] ?? '')),
            );
        }
        return new WebSearchResponse($query, $results);
    }
}
