<?php

namespace App\Exceptions;

use RuntimeException;

class GeocodingQuotaException extends RuntimeException
{
    public function __construct(string $message, public int $retryAfterSeconds)
    {
        parent::__construct($message);
    }
}
