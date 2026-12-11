<?php
declare(strict_types=1);

namespace App\Services\Ai\Tools\Exceptions;

use App\Services\Ai\Exceptions\ErrorCodeExceptionInterface;
use App\Services\Ai\Exceptions\RendersClientErrorCode;
use App\Services\Ai\Values\ClientErrorCode;

class ToolNotFoundException extends \RuntimeException implements ToolExceptionInterface, ErrorCodeExceptionInterface
{
    use RendersClientErrorCode;

    public function errorCode(): ClientErrorCode
    {
        return ClientErrorCode::ToolUnavailable;
    }

    public static function forCapability(string $capabilityKey): self
    {
        return new self(sprintf(
            'No active tool found for capability "%s". Ensure a tool with this capability is active and its MCP server is online.',
            $capabilityKey
        ));
    }

    public static function forName(string $toolName): self
    {
        return new self(sprintf(
            'No tool found with name "%s" on the current model.',
            $toolName
        ));
    }

    public static function forOfflineServer(string $toolName): self
    {
        return new self(sprintf(
            'The tool "%s" belongs to an MCP server that is currently offline.',
            $toolName
        ));
    }

    public static function forProviderNotSupportingCapability(string $capabilityKey): self
    {
        return new self(sprintf(
            'The current provider does not support a native tool for capability "%s".',
            $capabilityKey
        ));
    }
}
