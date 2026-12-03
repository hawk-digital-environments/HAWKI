<?php
declare(strict_types=1);

namespace Tests\Unit\Services\Ai\Exceptions;

use App\Services\Ai\Exceptions\AiExceptionInterface;
use App\Services\Ai\Exceptions\ErrorCodeExceptionInterface;
use App\Services\Ai\Exceptions\ModelIdNotAvailableException;
use App\Services\Ai\Values\ClientErrorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\TestCase;

#[CoversClass(ModelIdNotAvailableException::class)]
class ModelIdNotAvailableExceptionTest extends TestCase
{
    // =========================================================================
    // forModelId
    // =========================================================================

    public function testItForModelIdNamesTheModelInTheLogOnlyMessage(): void
    {
        $sut = ModelIdNotAvailableException::forModelId('gpt-4o');

        static::assertSame('The model with ID "gpt-4o" is not available.', $sut->getMessage());
    }

    // =========================================================================
    // Client error code
    // =========================================================================

    public function testItCarriesTheModelUnavailableClientErrorCode(): void
    {
        $sut = ModelIdNotAvailableException::forModelId('gpt-4o');

        static::assertInstanceOf(AiExceptionInterface::class, $sut);
        static::assertInstanceOf(ErrorCodeExceptionInterface::class, $sut);
        static::assertSame(ClientErrorCode::ModelUnavailable, $sut->errorCode());
    }

    public function testItRendersOnlyCodeAndFallbackMessage(): void
    {
        $sut = ModelIdNotAvailableException::forModelId('fake-openai/gpt-4o');

        $rendered = $sut->render()->getData(true);

        static::assertSame(ClientErrorCode::ModelUnavailable->value, $rendered['code']);
        static::assertSame(ClientErrorCode::ModelUnavailable->fallbackMessage(), $rendered['message']);
        static::assertStringNotContainsString('gpt-4o', $rendered['message']);
    }
}
