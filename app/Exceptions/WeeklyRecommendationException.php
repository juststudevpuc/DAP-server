<?php

namespace App\Exceptions;

use RuntimeException;

class WeeklyRecommendationException extends RuntimeException
{
    public function __construct(string $message, public readonly int $statusCode)
    {
        parent::__construct($message);
    }
}
