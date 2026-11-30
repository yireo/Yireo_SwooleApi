<?php

declare(strict_types=1);

namespace Yireo\SwooleApi\Http;

class RequestValidator
{
    public function isValid(string $method, string $body): bool
    {
        if ($body === '') {
            return strtoupper($method) === 'GET';
        }

        json_decode($body);

        return json_last_error() === JSON_ERROR_NONE;
    }
}
