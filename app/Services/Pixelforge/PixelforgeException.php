<?php

namespace App\Services\Pixelforge;

use RuntimeException;

final class PixelforgeException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status);
    }

    /** Worth retrying later with the same Idempotency-Key. */
    public function isRetryable(): bool
    {
        return in_array($this->errorCode, ['overloaded', 'rate_limit_exceeded', 'concurrency_limit_exceeded', 'network_error', 'server_error'], true);
    }
}
