<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Ai\Tools;

use App\Collections\AiToolCollection;
use App\Models\Ai\AiModel;
use App\Models\Ai\AiProvider;
use App\Models\Ai\AiTool;
use App\Models\Ai\McpServer;
use App\Services\Ai\Models\Capabilities\Values\NativeAiModelCapabilities;
use App\Services\Ai\Models\Settings\Values\AiModelSettings;
use App\Services\Ai\Providers\Adapters\Contracts\ProviderAdapterInterface;
use App\Services\Ai\Providers\AiProviderProxyResolver;
use App\Services\Ai\Providers\Values\AiProviderProxy;
use App\Services\Ai\Tools\CapabilityAvailability;
use App\Services\Ai\Tools\Values\ToolType;
use App\Services\Ai\Values\OnlineStatus;
use Laravel\Ai\Providers\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\TestCase;

#[CoversClass(CapabilityAvailability::class)]
final class CapabilityAvailabilityTest extends TestCase
{
    private const CAPABILITY = 'web_fetch';

    public function testItConstructs(): void
    {
        self::assertInstanceOf(CapabilityAvailability::class, $this->makeSut($this->makeProvider()));
    }

    public static function provideItDetectsNativeSupport(): iterable
    {
        yield 'declared, active, implemented' => [true, true, [self::CAPABILITY], true, self::CAPABILITY, true];
        yield 'model inactive' => [false, true, [self::CAPABILITY], true, self::CAPABILITY, false];
        yield 'native capabilities disabled' => [true, false, [self::CAPABILITY], true, self::CAPABILITY, false];
        yield 'capability not declared' => [true, true, [], true, self::CAPABILITY, false];
        yield 'provider inactive' => [true, true, [self::CAPABILITY], false, self::CAPABILITY, false];
        yield 'adapter lacks implementation' => [true, true, [self::CAPABILITY], true, null, false];
    }

    #[DataProvider('provideItDetectsNativeSupport')]
    public function testItDetectsNativeSupport(
        bool $active,
        bool $nativeAllowed,
        array $declared,
        bool $providerActive,
        ?string $adapterImplements,
        bool $expected,
    ): void {
        $provider = $this->makeProvider($providerActive);
        $model = $this->makeModel($provider, $active, $nativeAllowed, $declared);

        $sut = $this->makeSut($provider, $adapterImplements);

        static::assertSame($expected, $sut->hasNativeSupport($model, self::CAPABILITY));
    }

    public function testItListsOnlyActiveOnlineToolsMappedToTheCapability(): void
    {
        $provider = $this->makeProvider();
        $model = $this->makeModel($provider, tools: [
            $this->makeTool('matching', self::CAPABILITY),
            $this->makeTool('other_capability', 'web_search'),
            $this->makeTool('inactive', self::CAPABILITY, false),
            $this->makeTool('offline', self::CAPABILITY, true, OnlineStatus::OFFLINE),
            $this->makeTool('online', self::CAPABILITY, true, OnlineStatus::ONLINE),
            $this->makeTool('remapped', 'web_search', true, null, self::CAPABILITY),
        ]);

        $names = $this->makeSut($provider)->fulfillingTools($model, self::CAPABILITY)->pluck('name')->all();

        static::assertSame(['matching', 'online', 'remapped'], $names);
    }

    public function testItIgnoresOfflineStatusOfFunctionTools(): void
    {
        $provider = $this->makeProvider();
        $model = $this->makeModel($provider, tools: [$this->makeTool('function', self::CAPABILITY)]);

        static::assertCount(1, $this->makeSut($provider)->fulfillingTools($model, self::CAPABILITY));
    }

    public static function provideItChecksFulfilment(): iterable
    {
        yield 'native with support' => [true, [], 'native', true];
        yield 'native without support' => [false, [], 'native', false];
        yield 'auto through native support' => [true, [], 'auto', true];
        yield 'auto through assigned tool' => [false, ['assigned'], 'auto', true];
        yield 'auto with nothing' => [false, [], 'auto', false];
        yield 'named tool assigned' => [false, ['assigned'], 'assigned', true];
        yield 'named tool not assigned' => [false, ['other'], 'assigned', false];
    }

    #[DataProvider('provideItChecksFulfilment')]
    public function testItChecksFulfilment(bool $nativeSupport, array $toolNames, string $innerTool, bool $expected): void
    {
        $provider = $this->makeProvider();
        $model = $this->makeModel(
            $provider,
            $nativeSupport,
            $nativeSupport,
            $nativeSupport ? [self::CAPABILITY] : [],
            array_map(fn (string $name): AiTool => $this->makeTool($name, self::CAPABILITY), $toolNames),
        );

        $sut = $this->makeSut($provider, $nativeSupport ? self::CAPABILITY : null);

        static::assertSame($expected, $sut->isFulfillable($model, self::CAPABILITY, $innerTool));
    }

    private function makeSut(AiProvider $provider, ?string $adapterImplements = self::CAPABILITY): CapabilityAvailability
    {
        $adapter = $this->createMock(ProviderAdapterInterface::class);
        $adapter->method('getNativeToolFactoryForCapability')->willReturnCallback(
            static fn (string $capability): ?\Closure => $capability === $adapterImplements ? static fn () => null : null,
        );

        $resolver = $this->createMock(AiProviderProxyResolver::class);
        $resolver->method('resolveForModel')->willReturn(new AiProviderProxy(
            provider: $provider,
            adapter: $adapter,
            driver: $this->createMock(Provider::class),
        ));

        return new CapabilityAvailability($resolver);
    }

    private function makeProvider(bool $active = true): AiProvider
    {
        return (new AiProvider())->forceFill(['active' => $active]);
    }

    private function makeModel(
        AiProvider $provider,
        bool $active = true,
        bool $nativeAllowed = true,
        array $declared = [],
        array $tools = [],
    ): AiModel {
        $model = (new AiModel())->forceFill([
            'active' => $active,
            'settings' => AiModelSettings::fromArray(['tool_calling' => true, 'native_capabilities' => $nativeAllowed]),
            'native_capabilities' => NativeAiModelCapabilities::fromArray($declared),
        ]);
        $model->setRelation('provider', $provider);
        $model->setRelation('tools', new AiToolCollection($tools));

        return $model;
    }

    private function makeTool(
        string $name,
        string $capability,
        bool $active = true,
        ?OnlineStatus $serverStatus = null,
        ?string $mappedCapability = null,
    ): AiTool {
        $tool = (new AiTool())->forceFill([
            'type' => $serverStatus === null ? ToolType::FUNCTION : ToolType::MCP,
            'name' => $name,
            'capability' => $capability,
            'mapped_capability' => $mappedCapability,
            'active' => $active,
        ]);
        $tool->setRelation(
            'server',
            $serverStatus === null ? null : (new McpServer())->forceFill(['status' => $serverStatus]),
        );

        return $tool;
    }
}
