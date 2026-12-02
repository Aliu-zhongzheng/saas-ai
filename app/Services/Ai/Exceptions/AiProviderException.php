<?php

namespace App\Services\Ai\Exceptions;

use App\Support\ErrorCode;

/**
 * Provider call failure — carries retryable + timeout hints for the dispatcher.
 * Provider 调用异常：携带 retryable / timeout 语义，供 Service 层决定后续动作。
 */
final class AiProviderException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable = true,
        public readonly bool $timeout = false,
        int $code = ErrorCode::AI_PROVIDER_ERROR,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
