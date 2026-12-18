<?php
declare(strict_types=1);

namespace Tests\Unit\Services\WebSearch\Providers;

use App\Services\WebSearch\Exceptions\WebSearchFailedException;
use App\Services\WebSearch\Providers\StaanSearch;
use App\Services\WebSearch\Values\WebSearchResult;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(StaanSearch::class)]
class StaanSearchTest extends TestCase
{
    private const API_URL = 'https://staan.test/v2/search/web';

    private function makeSut(
        string $apiKey = 'secret',
        string $apiUrl = self::API_URL,
        string $market = 'de-de',
        bool $extraSnippets = true,
    ): StaanSearch {
        return new StaanSearch(Http::getFacadeRoot(), $apiKey, $apiUrl, $market, $extraSnippets);
    }

    public function testItConstructs(): void
    {
        static::assertInstanceOf(StaanSearch::class, $this->makeSut());
    }

    public function testItRequestsExtraSnippetsAndUsesThemAsContent(): void
    {
        Http::fake([self::API_URL => Http::response(['web' => ['results' => [
            [
                'title' => 'First',
                'url' => 'https://a.test',
                'snippet' => 'SERP A',
                'extra_snippets' => [['chunk' => 'Passage 1', 'score' => 0.9], ['chunk' => 'Passage 2', 'score' => 0.5]],
            ],
            ['title' => 'No url', 'snippet' => 'skipped'],
            // Page could not be fetched: falls back to the SERP snippet.
            ['title' => 'Second', 'url' => 'https://b.test', 'snippet' => 'SERP B', 'extra_snippets' => []],
            ['title' => 'Third', 'url' => 'https://c.test', 'snippet' => 'over the limit'],
        ]]])]);

        $response = $this->makeSut()->search('hawki', 2);

        static::assertSame('hawki', $response->query);
        static::assertEquals([
            new WebSearchResult('First', 'https://a.test', "Passage 1\n\nPassage 2"),
            new WebSearchResult('Second', 'https://b.test', 'SERP B'),
        ], $response->results);

        Http::assertSent(static fn(HttpRequest $request) => $request->url() === self::API_URL
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer secret')
            && $request['q'] === 'hawki'
            && $request['market'] === 'de-de'
            && $request['extra_snippets'] === true
            && $request['max_snippets'] === 3
            && $request['min_score'] === 0.2
        );
    }

    public function testItSendsAPlainSearchWhenExtraSnippetsAreDisabled(): void
    {
        Http::fake([self::API_URL => Http::response(['web' => ['results' => [
            ['title' => 'First', 'url' => 'https://a.test', 'snippet' => 'SERP A'],
        ]]])]);

        $response = $this->makeSut(market: '', extraSnippets: false)->search('hawki');

        static::assertEquals([new WebSearchResult('First', 'https://a.test', 'SERP A')], $response->results);
        Http::assertSent(static fn(HttpRequest $request) => $request->data() === ['q' => 'hawki']);
    }

    public function testItTruncatesQueriesToTheApiLimit(): void
    {
        Http::fake([self::API_URL => Http::response(['web' => ['results' => []]])]);

        $this->makeSut()->search(str_repeat('ä', 500));

        Http::assertSent(static fn(HttpRequest $request) => mb_strlen($request['q']) === 400);
    }

    public function testItThrowsWhenTheApiKeyIsMissing(): void
    {
        Http::fake();

        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage('Staan web search configuration is missing.');

        try {
            $this->makeSut('')->search('hawki');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function testItWrapsHttpErrorsIntoAWebSearchFailedException(): void
    {
        Http::fake([self::API_URL => Http::response(['message' => 'Too many requests'], 429)]);

        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage('Staan connection error');

        $this->makeSut()->search('hawki');
    }
}
