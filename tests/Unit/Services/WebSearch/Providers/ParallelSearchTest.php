<?php
declare(strict_types=1);

namespace Tests\Unit\Services\WebSearch\Providers;

use App\Services\WebSearch\Exceptions\WebSearchFailedException;
use App\Services\WebSearch\Providers\ParallelSearch;
use App\Services\WebSearch\Values\WebSearchResult;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

#[CoversClass(ParallelSearch::class)]
class ParallelSearchTest extends TestCase
{
    private const API_URL = 'https://eu.parallel.test/v1/search';

    private function makeSut(
        string $apiKey = 'secret',
        string $apiUrl = self::API_URL,
        string $mode = 'fast',
        string $location = '',
        int $maxCharsTotal = 8000,
    ): ParallelSearch {
        return new ParallelSearch(Http::getFacadeRoot(), $apiKey, $apiUrl, $mode, $location, $maxCharsTotal);
    }

    public function testItConstructs(): void
    {
        static::assertInstanceOf(ParallelSearch::class, $this->makeSut());
    }

    public function testItSendsTheQueryOnlyInTheJsonBodyAndNormalizesTheResponse(): void
    {
        Http::fake([self::API_URL => Http::response(['search_id' => 'search_1', 'results' => [
            [
                'title' => 'First',
                'url' => 'https://a.test',
                'publish_date' => null,
                'excerpts' => ['Excerpt 1', "  Excerpt 2  ", '', 'Excerpt 3'],
            ],
            ['title' => 'No url', 'excerpts' => ['skipped']],
            ['title' => null, 'url' => 'https://b.test', 'excerpts' => ['Excerpt B']],
            ['title' => 'No excerpts', 'url' => 'https://c.test', 'excerpts' => []],
            ['title' => 'Over the limit', 'url' => 'https://d.test', 'excerpts' => ['never returned']],
        ]])]);

        $response = $this->makeSut()->search('hawki', 3);

        static::assertSame('hawki', $response->query);
        static::assertEquals([
            new WebSearchResult('First', 'https://a.test', "Excerpt 1\n\nExcerpt 2\n\nExcerpt 3"),
            new WebSearchResult('', 'https://b.test', 'Excerpt B'),
            new WebSearchResult('No excerpts', 'https://c.test', ''),
        ], $response->results);

        Http::assertSent(static fn(HttpRequest $request) => $request->url() === self::API_URL
            && $request->method() === 'POST'
            && $request->hasHeader('x-api-key', 'secret')
            && !$request->hasHeader('Authorization')
            && !$request->hasHeader('Cookie')
            && $request['objective'] === 'hawki'
            && $request['search_queries'] === ['hawki']
            && $request['mode'] === 'fast'
            && $request['max_chars_total'] === 8000
            && $request['advanced_settings'] === ['max_results' => 3]
            && !isset($request['session_id'])
        );
    }

    #[DataProvider('provideModes')]
    public function testItSendsTheConfiguredModeLocationAndCharLimit(string $configured, string $sent): void
    {
        Http::fake([self::API_URL => Http::response(['results' => []])]);

        $this->makeSut(mode: $configured, location: 'DE', maxCharsTotal: 5000)->search('hawki', 7);

        Http::assertSent(static fn(HttpRequest $request) => $request['mode'] === $sent
            && $request['advanced_settings'] === ['max_results' => 7, 'location' => 'de']
            && $request['max_chars_total'] === 5000
        );
    }

    public static function provideModes(): iterable
    {
        yield 'turbo' => ['turbo', 'turbo'];
        yield 'fast' => ['fast', 'fast'];
        yield 'basic' => ['basic', 'basic'];
        yield 'upper case is normalized' => ['FAST', 'fast'];
        yield 'empty falls back to fast' => ['', 'fast'];
    }

    #[DataProvider('provideUnsupportedModes')]
    public function testItRefusesAModeTheEuEndpointDoesNotServe(string $mode): void
    {
        Http::fake();

        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage('Parallel web search configuration is invalid: mode');

        try {
            $this->makeSut(mode: $mode)->search('hawki');
        } finally {
            Http::assertNothingSent();
        }
    }

    public static function provideUnsupportedModes(): iterable
    {
        yield 'advanced, the API default' => ['advanced'];
        yield 'unknown' => ['ultra'];
    }

    public function testItCapsTheObjectiveAtTheApiLimitAndKeepsTheFullQuery(): void
    {
        Http::fake([self::API_URL => Http::response(['results' => []])]);

        $query = str_repeat('ä', 5001);
        $response = $this->makeSut()->search($query);

        static::assertSame($query, $response->query);
        Http::assertSent(static fn(HttpRequest $request) => mb_strlen($request['objective']) === 5000
            && $request['search_queries'] === [$query]
        );
    }

    public function testItThrowsWhenTheApiKeyIsMissing(): void
    {
        Http::fake();

        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage('Parallel web search configuration is missing.');

        try {
            $this->makeSut('')->search('hawki');
        } finally {
            Http::assertNothingSent();
        }
    }

    #[DataProvider('provideErrorStatuses')]
    public function testItWrapsHttpErrorsIntoAWebSearchFailedException(int $status): void
    {
        Http::fake([self::API_URL => Http::response(['type' => 'error', 'error' => ['message' => 'Request validation error.']], $status)]);

        try {
            $this->makeSut()->search('hawki');
            static::fail('WebSearchFailedException was not thrown.');
        } catch (WebSearchFailedException $exception) {
            static::assertSame($status, $exception->httpStatus());
            static::assertStringStartsWith('WebSearch failed: Parallel connection error', $exception->getMessage());
            static::assertStringNotContainsString('hawki', $exception->getMessage());
        }
    }

    public static function provideErrorStatuses(): iterable
    {
        yield 'invalid key' => [401];
        yield 'validation error' => [422];
        yield 'rate limit' => [429];
        yield 'server error' => [503];
    }
}
