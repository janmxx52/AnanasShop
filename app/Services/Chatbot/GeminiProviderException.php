<?php

namespace App\Services\Chatbot;

use RuntimeException;

class GeminiProviderException extends RuntimeException
{
    public function __construct(
        public readonly string $category,
        string $message,
        public readonly int $httpStatus = 503,
        public readonly array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
