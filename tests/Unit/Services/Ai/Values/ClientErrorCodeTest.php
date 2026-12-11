<?php
declare(strict_types=1);

namespace Tests\Unit\Services\Ai\Values;

use App\Services\Ai\Values\ClientErrorCode;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Tests\TestCase;

#[CoversClass(ClientErrorCode::class)]
class ClientErrorCodeTest extends TestCase
{
    // =========================================================================
    // Helpers
    // =========================================================================

    private function requestException(int $status): RequestException
    {
        return new RequestException(new Response(new PsrResponse($status)));
    }

    // =========================================================================
    // fromThrowable: direct causes
    // =========================================================================

    public function testItMapsRateLimitedToProviderBusy(): void
    {
        static::assertSame(ClientErrorCode::ProviderBusy, ClientErrorCode::fromThrowable(RateLimitedException::forProvider('openai')));
    }

    public function testItMapsProviderOverloadedToProviderBusy(): void
    {
        static::assertSame(ClientErrorCode::ProviderBusy, ClientErrorCode::fromThrowable(ProviderOverloadedException::forProvider('openai')));
    }

    public function testItMapsConnectionExceptionToProviderUnreachable(): void
    {
        static::assertSame(ClientErrorCode::ProviderUnreachable, ClientErrorCode::fromThrowable(new ConnectionException('cURL error 28')));
    }

    public function testItMapsTooManyRequestsResponseToProviderBusy(): void
    {
        static::assertSame(ClientErrorCode::ProviderBusy, ClientErrorCode::fromThrowable($this->requestException(429)));
    }

    public function testItMapsServerErrorResponseToProviderUnreachable(): void
    {
        static::assertSame(ClientErrorCode::ProviderUnreachable, ClientErrorCode::fromThrowable($this->requestException(503)));
    }

    public function testItMapsClientErrorResponseToGenerationFailed(): void
    {
        static::assertSame(ClientErrorCode::GenerationFailed, ClientErrorCode::fromThrowable($this->requestException(400)));
    }

    public function testItMapsUnknownThrowableToGenerationFailed(): void
    {
        static::assertSame(ClientErrorCode::GenerationFailed, ClientErrorCode::fromThrowable(new RuntimeException('nope')));
    }

    // =========================================================================
    // fromThrowable: wrapped causes
    // =========================================================================

    public function testItClassifiesWrappedRateLimitByUnderlyingCause(): void
    {
        $e = new RuntimeException('wrapped', previous: RateLimitedException::forProvider('openai'));

        static::assertSame(ClientErrorCode::ProviderBusy, ClientErrorCode::fromThrowable($e));
    }

    public function testItClassifiesWrappedConnectionErrorByUnderlyingCause(): void
    {
        $e = new RuntimeException('wrapped', previous: new ConnectionException('cURL error 7'));

        static::assertSame(ClientErrorCode::ProviderUnreachable, ClientErrorCode::fromThrowable($e));
    }

    public function testItClassifiesByFirstRecognizableCauseInTheChain(): void
    {
        // The outer ConnectionException wins over the deeper RateLimitedException.
        $e = new ConnectionException('outer', 0, RateLimitedException::forProvider('openai'));

        static::assertSame(ClientErrorCode::ProviderUnreachable, ClientErrorCode::fromThrowable($e));
    }

    // =========================================================================
    // Wire values and fallback messages
    // =========================================================================

    public function testItSerializesToTheStableClientFacingCodes(): void
    {
        static::assertSame('TOOL_UNAVAILABLE', ClientErrorCode::ToolUnavailable->value);
        static::assertSame('MODEL_UNAVAILABLE', ClientErrorCode::ModelUnavailable->value);
        static::assertSame('PROVIDER_UNREACHABLE', ClientErrorCode::ProviderUnreachable->value);
        static::assertSame('PROVIDER_BUSY', ClientErrorCode::ProviderBusy->value);
        static::assertSame('GENERATION_FAILED', ClientErrorCode::GenerationFailed->value);
    }

    public function testEveryCodeHasAFallbackMessage(): void
    {
        foreach (ClientErrorCode::cases() as $code) {
            static::assertNotSame('', $code->fallbackMessage(), $code->value);
        }
    }
}
