<?php
declare(strict_types=1);

namespace Tests\Unit\Http\Controllers;

use App\Http\Controllers\StreamController;
use App\Models\User;
use App\Services\Ai\Agents\Contracts\AgentInterface;
use App\Services\Ai\AiService;
use App\Services\Ai\Exceptions\ModelIdNotAvailableException;
use App\Services\Ai\Extensions\HawkiExtensionsRegistry;
use App\Services\Ai\Models\Identifiers\ModelFinder;
use App\Services\Ai\UsageAnalyzerService;
use App\Services\Ai\Values\ClientErrorCode;
use App\Services\Chat\Message\Handlers\GroupMessageHandler;
use App\Services\Chat\Room\Repositories\RoomRepository;
use App\Services\ExternalContent\CitationUrlCleaner;
use App\Services\Storage\AvatarStorageService;
use App\Services\Users\Repositories\UserRepository;
use Generator;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\TestCase;

#[CoversClass(StreamController::class)]
class StreamControllerErrorPacketTest extends TestCase
{
    // =========================================================================
    // Helpers
    // =========================================================================

    /** Streams a run whose agent fails with `failure` and returns the last packet the client receives. */
    private function lastPacketOfFailedRun(\Throwable $failure): array
    {
        $agent = $this->createMock(AgentInterface::class);
        $agent->method('sendStreaming')->willThrowException($failure);

        $aiService = $this->createMock(AiService::class);

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('findHawki')->willReturn((new User())->forceFill(['username' => 'hawki', 'name' => 'HAWKI']));

        $controller = new StreamController(
            $this->createMock(UsageAnalyzerService::class),
            $aiService,
            $this->createMock(AvatarStorageService::class),
            $this->createMock(GroupMessageHandler::class),
            $this->createMock(LoggerInterface::class),
            $userRepository,
            $this->createMock(RoomRepository::class),
            $this->createMock(CitationUrlCleaner::class),
            new HawkiExtensionsRegistry(),
            $this->createMock(ModelFinder::class),
        );

        $stream = (new \ReflectionMethod($controller, 'handleStreamingRequest'))
            ->invoke($controller, ['payload' => ['model' => 'fake-openai/fake-model']], $agent);
        static::assertInstanceOf(Generator::class, $stream);

        $packets = [];
        foreach ($stream as $line) {
            $packets[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        }
        $last = $packets[array_key_last($packets)];
        static::assertIsArray($last);

        return $last;
    }

    // =========================================================================
    // Error packets
    // =========================================================================

    public function testAStreamedRunThatFailsDuringGenerationEndsWithACodedErrorPacket(): void
    {
        $last = $this->lastPacketOfFailedRun(new RuntimeException('Secret internal detail'));

        static::assertSame('error', $last['type']);
        static::assertSame('GENERATION_FAILED', $last['code']);
        static::assertTrue($last['isDone']);
        // Only the static fallback message travels; the exception's detail stays in the log.
        static::assertSame(ClientErrorCode::GenerationFailed->fallbackMessage(), $last['content']);
        static::assertStringNotContainsString('Secret internal detail', $last['content']);
    }

    public function testAStreamedRunWhoseProviderIsUnreachableEndsWithItsCode(): void
    {
        $last = $this->lastPacketOfFailedRun(new RequestException(new Response(new PsrResponse(503))));

        static::assertSame('error', $last['type']);
        static::assertSame('PROVIDER_UNREACHABLE', $last['code']);
        static::assertSame(ClientErrorCode::ProviderUnreachable->fallbackMessage(), $last['content']);
    }

    public function testAStreamedRunAbortedByACodedExceptionCarriesItsCode(): void
    {
        $last = $this->lastPacketOfFailedRun(ModelIdNotAvailableException::forModelId('gpt-4o'));

        static::assertSame('error', $last['type']);
        static::assertSame('MODEL_UNAVAILABLE', $last['code']);
        static::assertSame(ClientErrorCode::ModelUnavailable->fallbackMessage(), $last['content']);
        static::assertStringNotContainsString('gpt-4o', $last['content']);
    }
}
