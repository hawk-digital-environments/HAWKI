<?php
declare(strict_types=1);

namespace Tests\Unit\Services\WebSearch\Implementations;

use App\Services\WebSearch\Exceptions\WebSearchFailedException;
use App\Services\WebSearch\Implementations\SearxngSearch;
use App\Services\WebSearch\Values\WebSearchResult;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(SearxngSearch::class)]
class SearxngSearchTest extends TestCase
{
    private const API_URL = 'https://searx.test/search';

    private function makeSut(string $apiUrl = self::API_URL): SearxngSearch
    {
        return new SearxngSearch(
            Http::getFacadeRoot(),
            new ConfigRepository(['web_search' => ['services' => ['searxng' => ['api_url' => $apiUrl]]]]),
        );
    }

    public function testItSendsTheQueryAndNormalizesTheResponse(): void
    {
        Http::fake([self::API_URL . '*' => Http::response([
            'query' => 'hawki',
            'results' => [
                ['title' => '<b>HAWKI</b> docs', 'url' => 'https://a.test', 'content' => 'About <b>HAWKI</b>', 'engine' => 'duckduckgo'],
                ['title' => 'No url', 'url' => null, 'content' => 'skipped'],
                ['title' => 'No content', 'url' => 'https://b.test'],
                ['title' => 'Over the limit', 'url' => 'https://c.test', 'content' => 'cut'],
            ],
            'answers' => [],
            'unresponsive_engines' => [],
        ])]);

        $response = $this->makeSut()->search('hawki', 2);

        static::assertSame('hawki', $response->query);
        static::assertEquals([
            new WebSearchResult('HAWKI docs', 'https://a.test', 'About HAWKI'),
            new WebSearchResult('No content', 'https://b.test', ''),
        ], $response->results);

        Http::assertSent(static fn(HttpRequest $request) => str_starts_with($request->url(), self::API_URL)
            && $request->method() === 'GET'
            && $request['q'] === 'hawki'
            && $request['format'] === 'json'
        );
    }

    public function testItReturnsNoResultsWhenTheResponseHasNone(): void
    {
        Http::fake([self::API_URL . '*' => Http::response(['query' => 'hawki', 'results' => []])]);

        static::assertSame([], $this->makeSut()->search('hawki')->results);
    }

    public function testItThrowsWhenTheApiUrlIsMissing(): void
    {
        Http::fake();

        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage('SearXNG web search configuration is missing.');

        try {
            $this->makeSut('')->search('hawki');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function testItExplainsAForbiddenResponseAsDisabledJsonFormat(): void
    {
        Http::fake([self::API_URL . '*' => Http::response('Forbidden', 403)]);

        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage('enable "json" in search.formats');

        $this->makeSut()->search('hawki');
    }

    public function testItWrapsOtherHttpErrorsIntoAWebSearchFailedException(): void
    {
        Http::fake([self::API_URL . '*' => Http::response('rate limited', 429)]);

        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage('SearXNG connection error');

        $this->makeSut()->search('hawki');
    }
}
