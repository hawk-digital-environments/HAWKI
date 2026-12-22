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
 * Parallel Search API on its EU endpoint: the search is processed in the EU and neither the request
 * nor the response content is retained. Billing, metrics and edge logs without content stay in the US.
 *
 * @see https://docs.parallel.ai/api-reference/search/web
 * @see https://docs.parallel.ai/resources/eu-data-residency
 */
class ParallelSearch implements WebSearchInterface
{
    /** The EU endpoint answers `advanced`, Parallel's default mode, with HTTP 422, so the mode is always sent. */
    private const MODES = ['turbo', 'fast', 'basic'];

    /** Parallel rejects a longer objective with HTTP 422; keyword queries over 200 characters it truncates itself. */
    private const MAX_OBJECTIVE_LENGTH = 5000;

    private const TIMEOUT = 10;

    public function __construct(
        private readonly HttpFactory $http,
        #[Config('web_search.services.parallel.api_key')]
        private readonly string $apiKey,
        #[Config('web_search.services.parallel.api_url')]
        private readonly string $apiUrl,
        #[Config('web_search.services.parallel.mode')]
        private readonly string $mode,
        #[Config('web_search.services.parallel.location')]
        private readonly string $location,
        #[Config('web_search.services.parallel.max_chars_total')]
        private readonly int $maxCharsTotal,
    ) {
    }

    public function search(string $query, int $maxResults = 5): WebSearchResponse
    {
        $apiKey = trim($this->apiKey);
        $apiUrl = trim($this->apiUrl);
        if ($apiKey === '' || $apiUrl === '') {
            throw WebSearchFailedException::missingConfiguration('Parallel');
        }

        $mode = strtolower(trim($this->mode)) ?: 'fast';
        if (!in_array($mode, self::MODES, true)) {
            throw WebSearchFailedException::invalidConfiguration(
                'Parallel',
                "mode '{$this->mode}' is not served by the EU endpoint, use one of: " . implode(', ', self::MODES) . '.'
            );
        }

        $advancedSettings = ['max_results' => $maxResults];
        $location = strtolower(trim($this->location));
        if ($location !== '') {
            $advancedSettings['location'] = $location;
        }

        try {
            $data = $this->http->acceptJson()
                ->withHeaders(['x-api-key' => $apiKey])
                ->timeout(self::TIMEOUT)
                ->post($apiUrl, [
                    'objective' => mb_substr($query, 0, self::MAX_OBJECTIVE_LENGTH),
                    'search_queries' => [$query],
                    'mode' => $mode,
                    'max_chars_total' => $this->maxCharsTotal,
                    'advanced_settings' => $advancedSettings,
                ])
                ->throw()
                ->json();
        } catch (\Throwable $exception) {
            throw WebSearchFailedException::connectionFailed('Parallel', $exception);
        }

        $results = [];
        foreach ($data['results'] ?? [] as $item) {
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
        $excerpts = [];
        foreach ($item['excerpts'] ?? [] as $excerpt) {
            $excerpt = is_string($excerpt) ? trim($excerpt) : '';
            if ($excerpt !== '') {
                $excerpts[] = $excerpt;
            }
        }
        return implode("\n\n", $excerpts);
    }
}
