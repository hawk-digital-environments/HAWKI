<?php
declare(strict_types=1);

namespace Tests\Unit\Services\Ai\ConfigFileSync\Syncers;

use App\Models\Ai\AiModel;
use App\Models\Ai\AiProvider;
use App\Services\Ai\ConfigFileSync\Syncers\ModelAndProviderSyncer;
use App\Services\Ai\ModelInformation\ModelInfoFetcher;
use App\Services\Ai\Models\Capabilities\Values\NativeAiModelCapabilities;
use App\Services\Ai\Models\Capabilities\Values\WellKnownCapabilities;
use App\Services\Ai\Models\Parameters\Values\AiModelParameters;
use App\Services\Ai\Models\Parameters\Values\WellKnownModelParams;
use App\Services\Ai\Models\Repositories\AiModelDescriptionRepository;
use App\Services\Ai\Models\Repositories\AiModelRepository;
use App\Services\Ai\Models\Repositories\AiModelUsageRuleRepository;
use App\Services\Ai\Providers\AiProviderProxyResolver;
use App\Services\Ai\Providers\Repositories\AiProviderRepository;
use App\Services\Ai\Providers\Values\ProviderSettings;
use App\Utils\JobMetrics;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Tests\TestCase;
use Tests\Unit\Services\Ai\ConfigFileSync\Syncers\ModelAndProviderSyncerTestFixtures\ExposedModelAndProviderSyncer;

#[CoversClass(ModelAndProviderSyncer::class)]
class ModelAndProviderSyncerTest extends TestCase
{
    // =========================================================================
    // Helpers
    // =========================================================================

    private function makeSut(array $providers = []): ModelAndProviderSyncer
    {
        return new ModelAndProviderSyncer(
            providers: $providers,
            modelRepository: $this->createMock(AiModelRepository::class),
            modelDescriptionRepository: $this->createMock(AiModelDescriptionRepository::class),
            providerRepository: $this->createMock(AiProviderRepository::class),
            providerProxyResolver: $this->createMock(AiProviderProxyResolver::class),
            useRuleRepository: $this->createMock(AiModelUsageRuleRepository::class),
            modelInfoFetcher: $this->createMock(ModelInfoFetcher::class),
        );
    }

    // =========================================================================
    // Construction
    // =========================================================================

    public function testItConstructs(): void
    {
        $sut = $this->makeSut();
        static::assertInstanceOf(ModelAndProviderSyncer::class, $sut);
    }

    // =========================================================================
    // getCurrentHash
    // =========================================================================

    public function testItGetCurrentHashReturnsMd5OfJsonEncodedProviders(): void
    {
        $providers = ['openAi' => ['active' => true]];
        $sut = $this->makeSut($providers);

        static::assertSame(md5(json_encode($providers)), $sut->getCurrentHash());
    }

    public function testItGetCurrentHashChangesWhenProvidersChange(): void
    {
        $hashA = $this->makeSut(['openAi' => ['active' => true]])->getCurrentHash();
        $hashB = $this->makeSut(['openAi' => ['active' => false]])->getCurrentHash();

        static::assertNotSame($hashA, $hashB);
    }

    public function testItGetCurrentHashIsStableForSameProviders(): void
    {
        $providers = ['openAi' => ['active' => true, 'models' => []]];
        $hashA = $this->makeSut($providers)->getCurrentHash();
        $hashB = $this->makeSut($providers)->getCurrentHash();

        static::assertSame($hashA, $hashB);
    }

    // =========================================================================
    // stripWellKnownPathSuffix (via subclass exposure)
    // =========================================================================

    public static function provideTestItStripWellKnownPathSuffixData(): iterable
    {
        yield 'strips /chat/completions suffix' => [
            'https://api.openai.com/v1/chat/completions',
            'https://api.openai.com/v1',
        ];
        yield 'strips /completions suffix' => [
            'https://api.openai.com/v1/completions',
            'https://api.openai.com/v1',
        ];
        yield 'leaves base url unchanged' => [
            'https://api.openai.com/v1',
            'https://api.openai.com/v1',
        ];
        yield 'strips suffix case-insensitively' => [
            'https://api.example.com/v1/CHAT/COMPLETIONS',
            'https://api.example.com/v1',
        ];
        yield 'does not strip unrelated path segments' => [
            'https://api.example.com/v1/generate',
            'https://api.example.com/v1/generate',
        ];
    }

    #[DataProvider('provideTestItStripWellKnownPathSuffixData')]
    public function testItStripsWellKnownPathSuffix(string $input, string $expected): void
    {
        $sut = new ExposedModelAndProviderSyncer(
            providers: [],
            modelRepository: $this->createMock(AiModelRepository::class),
            modelDescriptionRepository: $this->createMock(AiModelDescriptionRepository::class),
            providerRepository: $this->createMock(AiProviderRepository::class),
            providerProxyResolver: $this->createMock(AiProviderProxyResolver::class),
            useRuleRepository: $this->createMock(AiModelUsageRuleRepository::class),
            modelInfoFetcher: $this->createMock(ModelInfoFetcher::class),
        );

        static::assertSame($expected, $sut->exposeStripSuffix($input));
    }

    // =========================================================================
    // sync — missing adapter key
    // =========================================================================

    public function testItRecordsErrorForProviderWithNoAdapterKeyAndNoBuiltInMapping(): void
    {
        $sut = $this->makeSut(['unknownProvider' => ['active' => true, 'models' => []]]);
        $metrics = new JobMetrics('test', new NullLogger());

        $sut->sync($metrics);

        static::assertTrue($metrics->hasErrors());
    }

    // =========================================================================
    // sync — identifier constraints
    // =========================================================================

    public function testItRecordsErrorForProviderIdContainingTheIdentifierSeparator(): void
    {
        $providerRepository = $this->createMock(AiProviderRepository::class);
        $providerRepository->expects(static::never())->method('upsert');

        $sut = new ModelAndProviderSyncer(
            providers: ['my/provider' => ['active' => true, 'adapter_key' => 'openai', 'models' => []]],
            modelRepository: $this->createMock(AiModelRepository::class),
            modelDescriptionRepository: $this->createMock(AiModelDescriptionRepository::class),
            providerRepository: $providerRepository,
            providerProxyResolver: $this->createMock(AiProviderProxyResolver::class),
            useRuleRepository: $this->createMock(AiModelUsageRuleRepository::class),
            modelInfoFetcher: $this->createMock(ModelInfoFetcher::class),
        );
        $metrics = new JobMetrics('test', new NullLogger());

        $sut->sync($metrics);

        static::assertTrue($metrics->hasErrors());
    }

    public function testItSyncsAModelIdOnlyOncePerProvider(): void
    {
        $providerRepository = $this->createMock(AiProviderRepository::class);
        $providerRepository->method('upsert')->willReturn(new AiProvider(['provider_id' => 'gwdg']));
        $modelRepository = $this->createMock(AiModelRepository::class);
        $modelRepository->expects(static::once())->method('upsert')->willReturn(new AiModel());

        $sut = new ModelAndProviderSyncer(
            providers: ['gwdg' => ['active' => true, 'adapter_key' => 'openai', 'models' => [
                ['id' => 'gemma-4-31b-it'],
                ['id' => 'gemma-4-31b-it'],
            ]]],
            modelRepository: $modelRepository,
            modelDescriptionRepository: $this->createMock(AiModelDescriptionRepository::class),
            providerRepository: $providerRepository,
            providerProxyResolver: $this->createMock(AiProviderProxyResolver::class),
            useRuleRepository: $this->createMock(AiModelUsageRuleRepository::class),
            modelInfoFetcher: $this->createMock(ModelInfoFetcher::class),
        );
        $metrics = new JobMetrics('test', new NullLogger());

        $sut->sync($metrics);

        static::assertTrue($metrics->hasErrors());
    }

    // =========================================================================
    // sync — native capabilities config flag
    // =========================================================================

    private function makeSyncerCapturingModelUpsert(array $modelConfig, ModelInfoFetcher $modelInfoFetcher, array|null &$capturedUpsert): ModelAndProviderSyncer
    {
        $providerRepository = $this->createMock(AiProviderRepository::class);
        $providerRepository->method('upsert')->willReturn(new AiProvider(['provider_id' => 'gwdg']));

        $modelRepository = $this->createMock(AiModelRepository::class);
        $modelRepository->method('upsert')->willReturnCallback(function (...$args) use (&$capturedUpsert) {
            $capturedUpsert = $args;
            return new AiModel();
        });

        return new ExposedModelAndProviderSyncer(
            providers: ['gwdg' => ['active' => true, 'adapter_key' => 'openai', 'models' => [$modelConfig]]],
            modelRepository: $modelRepository,
            modelDescriptionRepository: $this->createMock(AiModelDescriptionRepository::class),
            providerRepository: $providerRepository,
            providerProxyResolver: $this->createMock(AiProviderProxyResolver::class),
            useRuleRepository: $this->createMock(AiModelUsageRuleRepository::class),
            modelInfoFetcher: $modelInfoFetcher,
        );
    }

    private function makeFetchedModelWithNativeCapabilities(): AiModel
    {
        $fetched = new AiModel(['model_id' => 'gemma-4-31b-it']);
        $fetched->native_capabilities = NativeAiModelCapabilities::fromArray([WellKnownCapabilities::WEB_SEARCH]);

        return $fetched;
    }

    public function testItStripsFetchedNativeCapabilitiesWhenTheConfigDeniesThem(): void
    {
        $modelInfoFetcher = $this->createMock(ModelInfoFetcher::class);
        $modelInfoFetcher->method('fetchSingle')->willReturn($this->makeFetchedModelWithNativeCapabilities());

        $capturedUpsert = null;
        $sut = $this->makeSyncerCapturingModelUpsert(
            ['id' => 'gemma-4-31b-it', 'tools' => ['tool_calling' => true, 'native_capabilities' => false]],
            $modelInfoFetcher,
            $capturedUpsert
        );

        $sut->sync(new JobMetrics('test', new NullLogger()));

        static::assertNotNull($capturedUpsert);
        static::assertSame([], $capturedUpsert[12]->toArray());
    }

    public function testItKeepsFetchedNativeCapabilitiesWhenTheConfigAllowsThem(): void
    {
        $modelInfoFetcher = $this->createMock(ModelInfoFetcher::class);
        $modelInfoFetcher->method('fetchSingle')->willReturn($this->makeFetchedModelWithNativeCapabilities());

        $capturedUpsert = null;
        $sut = $this->makeSyncerCapturingModelUpsert(
            ['id' => 'gemma-4-31b-it', 'tools' => ['tool_calling' => true, 'native_capabilities' => true]],
            $modelInfoFetcher,
            $capturedUpsert
        );

        $sut->sync(new JobMetrics('test', new NullLogger()));

        static::assertNotNull($capturedUpsert);
        static::assertTrue($capturedUpsert[12]->hasWebSearch());
    }

    public function testItStripsFetchedNativeCapabilitiesWhenToolCallingIsOff(): void
    {
        $modelInfoFetcher = $this->createMock(ModelInfoFetcher::class);
        $modelInfoFetcher->method('fetchSingle')->willReturn($this->makeFetchedModelWithNativeCapabilities());

        $capturedUpsert = null;
        $sut = $this->makeSyncerCapturingModelUpsert(
            ['id' => 'gemma-4-31b-it', 'tools' => ['tool_calling' => false, 'native_capabilities' => true]],
            $modelInfoFetcher,
            $capturedUpsert
        );

        $sut->sync(new JobMetrics('test', new NullLogger()));

        static::assertNotNull($capturedUpsert);
        static::assertSame([], $capturedUpsert[12]->toArray());
    }

    // =========================================================================
    // sync — adapter settings from the config file
    // =========================================================================

    public function testItSyncsTheAdapterSettingsOfAProviderEntry(): void
    {
        $capturedSettings = null;

        $providerRepository = $this->createMock(AiProviderRepository::class);
        $providerRepository->method('upsert')
            ->willReturnCallback(
                function (
                    string            $providerId,
                    string            $adapterKey,
                    string            $name,
                    bool              $active,
                    ?string           $apiUrl,
                    ?string           $modelStatusUrl,
                    ?string           $apiKey,
                    ?ProviderSettings $settings,
                ) use (&$capturedSettings): AiProvider {
                    $capturedSettings = $settings;

                    $provider = new AiProvider();
                    $provider->provider_id = $providerId;

                    return $provider;
                }
            );

        $sut = new ModelAndProviderSyncer(
            providers: [
                'gwdg' => [
                    'active' => true,
                    'api_key' => 'key',
                    'api_url' => 'https://chat-ai.academiccloud.de/v1',
                    'adapter' => [
                        'request_timeout' => 300,
                        'stall_timeout' => 60,
                    ],
                    'models' => [],
                ],
            ],
            modelRepository: $this->createMock(AiModelRepository::class),
            modelDescriptionRepository: $this->createMock(AiModelDescriptionRepository::class),
            providerRepository: $providerRepository,
            providerProxyResolver: $this->createMock(AiProviderProxyResolver::class),
            useRuleRepository: $this->createMock(AiModelUsageRuleRepository::class),
            modelInfoFetcher: $this->createMock(ModelInfoFetcher::class),
        );

        $sut->sync(new JobMetrics('test', new NullLogger()));

        static::assertInstanceOf(ProviderSettings::class, $capturedSettings);
        static::assertSame(
            ['request_timeout' => 300, 'stall_timeout' => 60],
            $capturedSettings->getAdapterSettings()
        );
    }

    // =========================================================================
    // sync — max_tool_calling_rounds
    // =========================================================================

    public static function provideMaxToolCallingRoundsCases(): iterable
    {
        yield 'positive value' => [3, 3];
        yield 'zero ("no limit") is kept, not skipped' => [0, 0];
        yield 'numeric string is cast' => ['2', 2];
        yield 'negative value is ignored' => [-1, null];
        yield 'non-numeric value is ignored' => ['abc', null];
        yield 'missing key is ignored' => [null, null];
    }

    #[DataProvider('provideMaxToolCallingRoundsCases')]
    public function testItParsesMaxToolCallingRounds(mixed $configValue, int|null $expected): void
    {
        $config = $configValue === null ? [] : ['max_tool_calling_rounds' => $configValue];

        $sut = new ExposedModelAndProviderSyncer(
            providers: [],
            modelRepository: $this->createMock(AiModelRepository::class),
            modelDescriptionRepository: $this->createMock(AiModelDescriptionRepository::class),
            providerRepository: $this->createMock(AiProviderRepository::class),
            providerProxyResolver: $this->createMock(AiProviderProxyResolver::class),
            useRuleRepository: $this->createMock(AiModelUsageRuleRepository::class),
            modelInfoFetcher: $this->createMock(ModelInfoFetcher::class),
        );

        static::assertSame($expected, $sut->exposeParseMaxToolCallingRounds($config));
    }

    // =========================================================================
    // sync — default_params.max_tokens
    // =========================================================================

    public function testItStoresTheConfiguredMaxTokensOnTheModel(): void
    {
        $capturedUpsert = null;
        $sut = $this->makeSyncerCapturingModelUpsert(
            ['id' => 'qwen3.6-35b-a3b', 'default_params' => ['temp' => 1.0, 'top_p' => 0.95, 'max_tokens' => 65_536]],
            $this->createMock(ModelInfoFetcher::class),
            $capturedUpsert
        );

        $sut->sync(new JobMetrics('test', new NullLogger()));

        static::assertNotNull($capturedUpsert);
        static::assertInstanceOf(AiModelParameters::class, $capturedUpsert[7]);
        static::assertSame(65_536, $capturedUpsert[7]->getMaxTokens());
        static::assertSame(1.0, $capturedUpsert[7]->getTemperature());
        static::assertSame(0.95, $capturedUpsert[7]->getTopP());
    }

    public function testItLeavesMaxTokensUnsetWhenTheConfigOmitsIt(): void
    {
        $capturedUpsert = null;
        $sut = $this->makeSyncerCapturingModelUpsert(
            ['id' => 'qwen3.6-35b-a3b', 'default_params' => ['temp' => 1.0, 'top_p' => 0.95]],
            $this->createMock(ModelInfoFetcher::class),
            $capturedUpsert
        );

        $sut->sync(new JobMetrics('test', new NullLogger()));

        static::assertNotNull($capturedUpsert);
        static::assertFalse($capturedUpsert[7]->has(WellKnownModelParams::MAX_TOKENS));
    }

    public function testItLeavesMaxTokensUnsetWhenTheConfiguredValueIsNoBudget(): void
    {
        $capturedUpsert = null;
        $sut = $this->makeSyncerCapturingModelUpsert(
            ['id' => 'qwen3.6-35b-a3b', 'default_params' => ['max_tokens' => 'abc']],
            $this->createMock(ModelInfoFetcher::class),
            $capturedUpsert
        );

        $sut->sync(new JobMetrics('test', new NullLogger()));

        static::assertNotNull($capturedUpsert);
        static::assertFalse($capturedUpsert[7]->has(WellKnownModelParams::MAX_TOKENS));
    }

    public static function provideMaxTokensCases(): iterable
    {
        yield 'positive value' => [65_536, 65_536];
        yield 'numeric string is cast' => ['16384', 16_384];
        yield 'zero is no budget and is ignored' => [0, null];
        yield 'negative value is ignored' => [-1, null];
        yield 'non-numeric value is ignored' => ['abc', null];
        yield 'missing key is ignored' => [null, null];
    }

    #[DataProvider('provideMaxTokensCases')]
    public function testItParsesMaxTokens(mixed $configValue, int|null $expected): void
    {
        $config = $configValue === null
            ? ['default_params' => ['temp' => 1.0]]
            : ['default_params' => ['max_tokens' => $configValue]];

        $sut = new ExposedModelAndProviderSyncer(
            providers: [],
            modelRepository: $this->createMock(AiModelRepository::class),
            modelDescriptionRepository: $this->createMock(AiModelDescriptionRepository::class),
            providerRepository: $this->createMock(AiProviderRepository::class),
            providerProxyResolver: $this->createMock(AiProviderProxyResolver::class),
            useRuleRepository: $this->createMock(AiModelUsageRuleRepository::class),
            modelInfoFetcher: $this->createMock(ModelInfoFetcher::class),
        );

        static::assertSame($expected, $sut->exposeParseMaxTokens($config));
    }

    public function testItParsesMaxTokensWithoutADefaultParamsEntry(): void
    {
        $sut = new ExposedModelAndProviderSyncer(
            providers: [],
            modelRepository: $this->createMock(AiModelRepository::class),
            modelDescriptionRepository: $this->createMock(AiModelDescriptionRepository::class),
            providerRepository: $this->createMock(AiProviderRepository::class),
            providerProxyResolver: $this->createMock(AiProviderProxyResolver::class),
            useRuleRepository: $this->createMock(AiModelUsageRuleRepository::class),
            modelInfoFetcher: $this->createMock(ModelInfoFetcher::class),
        );

        static::assertNull($sut->exposeParseMaxTokens([]));
        static::assertNull($sut->exposeParseMaxTokens(['default_params' => 'broken']));
    }
}
