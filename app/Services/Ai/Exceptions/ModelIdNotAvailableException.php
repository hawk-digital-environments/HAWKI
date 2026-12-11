<?php
declare(strict_types=1);


namespace App\Services\Ai\Exceptions;


use App\Services\Ai\Values\ClientErrorCode;

class ModelIdNotAvailableException extends \RuntimeException implements AiExceptionInterface, ErrorCodeExceptionInterface
{
    use RendersClientErrorCode;

    public function errorCode(): ClientErrorCode
    {
        return ClientErrorCode::ModelUnavailable;
    }

    public static function forModelId(string|int $modelId): self
    {
        return new self(sprintf('The model with ID "%s" is not available.', $modelId));
    }
}
