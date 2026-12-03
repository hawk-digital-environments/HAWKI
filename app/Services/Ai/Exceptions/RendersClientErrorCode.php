<?php

declare(strict_types=1);

namespace App\Services\Ai\Exceptions;

/** Renders the coded client error as the 422 JSON response: code and fallback message only.
 *
 * @phpstan-require-implements ErrorCodeExceptionInterface
 */
trait RendersClientErrorCode
{
    public function render(): \Illuminate\Http\JsonResponse
    {
        $code = $this->errorCode();

        return response()->json(['message' => $code->fallbackMessage(), 'code' => $code->value], 422);
    }
}
