<?php

declare(strict_types=1);

namespace Yireo\SwooleApi\Test\Unit\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yireo\SwooleApi\Http\RequestValidator;

class RequestValidatorTest extends TestCase
{
    #[DataProvider('isValidProvider')]
    public function testIsValid(string $method, string $body, bool $expected): void
    {
        $this->assertSame($expected, (new RequestValidator())->isValid($method, $body));
    }

    public static function isValidProvider(): array
    {
        return [
            'GET without body' => ['GET', '', true],
            'lowercase GET without body' => ['get', '', true],
            'GET with invalid body' => ['GET', 'not json', false],
            'POST without body' => ['POST', '', false],
            'POST with valid JSON' => ['POST', '{"query":"{ storeConfig { store_code } }"}', true],
            'lowercase POST with valid JSON' => ['post', '{"query":"{ a }"}', true],
            'POST with invalid JSON' => ['POST', '{"query":', false],
            'POST with plain text' => ['POST', 'not json', false],
        ];
    }
}
