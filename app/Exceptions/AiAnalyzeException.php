<?php

namespace App\Exceptions;

use RuntimeException;

class AiAnalyzeException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $statusCode = 500,
        public readonly string $errorCode = 'ai_analyze_error',
    ) {
        parent::__construct($message);
    }
}
