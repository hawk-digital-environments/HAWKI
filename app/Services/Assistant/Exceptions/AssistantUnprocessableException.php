<?php

declare(strict_types=1);

namespace App\Services\Assistant\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Base of the assistant domain's record-condition failures: rendered as 422
 * by the JSON:API exception parser, with the speaking message as detail.
 */
abstract class AssistantUnprocessableException extends UnprocessableEntityHttpException implements AssistantExceptionInterface
{
}
