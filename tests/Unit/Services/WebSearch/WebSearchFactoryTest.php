<?php
declare(strict_types=1);

namespace Tests\Unit\Services\WebSearch;

use App\Services\WebSearch\Providers\BraveSearch;
use App\Services\WebSearch\Providers\ParallelSearch;
use App\Services\WebSearch\Providers\SearxngSearch;
use App\Services\WebSearch\Providers\TavilySearch;
use App\Services\WebSearch\WebSearchFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

#[CoversClass(WebSearchFactory::class)]
class WebSearchFactoryTest extends TestCase
{
    public function testItConstructs(): void
    {
        $sut = $this->app->make(WebSearchFactory::class);

        static::assertInstanceOf(WebSearchFactory::class, $sut);
    }

    #[DataProvider('provideRegisteredProviders')]
    public function testItCreatesTheRegisteredProvider(string $provider, string $expected): void
    {
        $sut = $this->app->make(WebSearchFactory::class);

        static::assertInstanceOf($expected, $sut->create($provider));
    }

    public static function provideRegisteredProviders(): iterable
    {
        yield 'brave' => ['brave', BraveSearch::class];
        yield 'tavily' => ['tavily', TavilySearch::class];
        yield 'searxng' => ['searxng', SearxngSearch::class];
        yield 'parallel' => ['parallel', ParallelSearch::class];
    }

    public function testItReturnsNullForAnUnknownProvider(): void
    {
        $sut = $this->app->make(WebSearchFactory::class);

        static::assertNull($sut->create('bing'));
    }

    public function testItReturnsNullForAClassNotImplementingTheInterface(): void
    {
        config(['web_search.services.tavily.class' => \stdClass::class]);
        $sut = new WebSearchFactory($this->app, config('web_search.services'));

        static::assertNull($sut->create('tavily'));
    }
}
