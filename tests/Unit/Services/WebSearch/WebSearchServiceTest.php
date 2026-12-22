<?php
declare(strict_types=1);

namespace Tests\Unit\Services\WebSearch;

use App\Services\WebSearch\Exceptions\WebSearchFailedException;
use App\Services\WebSearch\Providers\BraveSearch;
use App\Services\WebSearch\Providers\ParallelSearch;
use App\Services\WebSearch\Providers\StaanSearch;
use App\Services\WebSearch\Providers\TavilySearch;
use App\Services\WebSearch\Values\WebSearchResponse;
use App\Services\WebSearch\Values\WebSearchResult;
use App\Services\WebSearch\WebSearchFactory;
use App\Services\WebSearch\WebSearchService;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tests\TestCase;

#[CoversClass(WebSearchService::class)]
#[CoversClass(WebSearchFailedException::class)]
class WebSearchServiceTest extends TestCase
{
    private TavilySearch&MockObject $tavily;
    private BraveSearch&MockObject $brave;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tavily = $this->createMock(TavilySearch::class);
        $this->brave = $this->createMock(BraveSearch::class);
        $this->app->instance(TavilySearch::class, $this->tavily);
        $this->app->instance(BraveSearch::class, $this->brave);
    }

    private function makeSut(string $default, string $fallback = '', LoggerInterface $logger = new NullLogger()): WebSearchService
    {
        return new WebSearchService($default, $fallback, $this->app->make(WebSearchFactory::class), $logger);
    }

    public function testItConstructs(): void
    {
        static::assertInstanceOf(WebSearchService::class, $this->makeSut('tavily'));
    }

    #[DataProvider('provideConfiguredProviders')]
    public function testItSearchesWithTheDefaultProvider(string $default, string $expected): void
    {
        $response = $this->response();
        $this->{$expected}->expects($this->once())->method('search')->with('hawki', 3)->willReturn($response);

        static::assertSame($response, $this->makeSut($default)->search('hawki', 3));
    }

    public static function provideConfiguredProviders(): iterable
    {
        yield 'brave' => ['brave', 'brave'];
        yield 'tavily' => ['tavily', 'tavily'];
        yield 'surrounding whitespace is ignored' => [' tavily ', 'tavily'];
    }

    public function testItThrowsWhenNoProviderIsConfigured(): void
    {
        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage('No web search provider is configured');

        $this->makeSut('')->search('hawki');
    }

    public function testItThrowsForAnUnknownDefaultProvider(): void
    {
        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage("Invalid default web search provider 'bing'.");

        $this->makeSut('bing')->search('hawki');
    }

    public function testItThrowsForAnUnknownFallbackProviderBeforeSearching(): void
    {
        $this->tavily->expects($this->never())->method('search');

        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage("Invalid fallback web search provider 'bing'.");

        $this->makeSut('tavily', 'bing')->search('hawki');
    }

    public function testTheFallbackIsNotUsedWhenTheDefaultSucceeds(): void
    {
        $response = $this->response();
        $this->tavily->method('search')->willReturn($response);
        $this->brave->expects($this->never())->method('search');

        static::assertSame($response, $this->makeSut('tavily', 'brave')->search('hawki'));
    }

    public function testAnEmptyResultIsNotRetried(): void
    {
        $this->tavily->method('search')->willReturn(new WebSearchResponse('hawki', []));
        $this->brave->expects($this->never())->method('search');

        static::assertSame([], $this->makeSut('tavily', 'brave')->search('hawki')->results);
    }

    public function testItUsesTheFallbackWhenTheDefaultFailsAndLogsWithoutTheQuery(): void
    {
        $response = $this->response();
        $this->tavily->method('search')->willThrowException(
            WebSearchFailedException::connectionFailed('Tavily', new RequestException(new Response(new Psr7Response(429))))
        );
        $this->brave->expects($this->once())->method('search')->with('hawki', 3)->willReturn($response);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            $this->anything(),
            ['provider' => 'tavily', 'fallback' => 'brave', 'status' => 429, 'cause' => RequestException::class]
        );

        static::assertSame($response, $this->makeSut('tavily', 'brave', $logger)->search('hawki', 3));
    }

    public function testItLogsAMissingConfigurationWithoutAnHttpStatus(): void
    {
        $response = $this->response();
        $this->tavily->method('search')->willThrowException(WebSearchFailedException::missingConfiguration('Tavily'));
        $this->brave->method('search')->willReturn($response);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            $this->anything(),
            ['provider' => 'tavily', 'fallback' => 'brave', 'status' => null, 'cause' => 'not configured']
        );

        static::assertSame($response, $this->makeSut('tavily', 'brave', $logger)->search('hawki'));
    }

    public function testItReportsBothFailuresWhenTheFallbackFailsToo(): void
    {
        $this->tavily->method('search')->willThrowException(WebSearchFailedException::missingConfiguration('Tavily'));
        $this->brave->method('search')->willThrowException(WebSearchFailedException::missingConfiguration('Brave'));

        $this->expectException(WebSearchFailedException::class);
        $this->expectExceptionMessage('default and fallback provider failed: WebSearch failed: Tavily web search configuration is missing. | WebSearch failed: Brave web search configuration is missing.');

        $this->makeSut('tavily', 'brave')->search('hawki');
    }

    public function testAFallbackEqualToTheDefaultIsIgnored(): void
    {
        $failure = WebSearchFailedException::missingConfiguration('Tavily');
        $this->tavily->expects($this->once())->method('search')->willThrowException($failure);

        $this->expectExceptionObject($failure);

        $this->makeSut('tavily', 'tavily')->search('hawki');
    }

    public function testItUsesParallelOnceWhenStaanFails(): void
    {
        $response = $this->response();
        $staan = $this->createMock(StaanSearch::class);
        $staan->expects($this->once())->method('search')->willThrowException(WebSearchFailedException::missingConfiguration('Staan'));
        $parallel = $this->createMock(ParallelSearch::class);
        $parallel->expects($this->once())->method('search')->with('hawki', 3)->willReturn($response);
        $this->app->instance(StaanSearch::class, $staan);
        $this->app->instance(ParallelSearch::class, $parallel);

        static::assertSame($response, $this->makeSut('staan', 'parallel')->search('hawki', 3));
    }

    private function response(): WebSearchResponse
    {
        return new WebSearchResponse('hawki', [new WebSearchResult('T', 'https://a.test', 'C')]);
    }
}
