<?php

declare(strict_types=1);

namespace Yireo\SwooleApi\Test\Unit\Http;

use PHPUnit\Framework\TestCase;
use Yireo\SwooleApi\Http\ServerGlobals;

class ServerGlobalsTest extends TestCase
{
    public function testHeadersOfPreviousRequestDoNotLeak(): void
    {
        $serverGlobals = new ServerGlobals(['PATH' => '/usr/bin', 'HTTP_AUTHORIZATION' => 'Bearer boot']);

        $first = $serverGlobals->build(['authorization' => 'Bearer secret', 'host' => 'example.com'], []);
        $this->assertSame('Bearer secret', $first['HTTP_AUTHORIZATION']);

        $second = $serverGlobals->build(['host' => 'example.com'], []);
        $this->assertArrayNotHasKey('HTTP_AUTHORIZATION', $second);
        $this->assertSame('/usr/bin', $second['PATH']);
    }

    public function testRequestValuesAreTakenFromSwooleServer(): void
    {
        $result = (new ServerGlobals([]))->build(
            ['content-type' => 'application/json', 'host' => 'example.com'],
            [
                'remote_addr' => '203.0.113.7',
                'server_port' => 4000,
                'request_uri' => '/graphql',
                'query_string' => 'query=foo',
                'request_method' => 'post',
            ]
        );

        $this->assertSame('203.0.113.7', $result['REMOTE_ADDR']);
        $this->assertSame(4000, $result['SERVER_PORT']);
        $this->assertSame('/graphql?query=foo', $result['REQUEST_URI']);
        $this->assertSame('POST', $result['REQUEST_METHOD']);
        $this->assertSame('application/json', $result['CONTENT_TYPE']);
        $this->assertSame('example.com', $result['HTTP_HOST']);
        $this->assertArrayNotHasKey('HTTPS', $result);
    }

    public function testMissingValuesFallBackToDefaults(): void
    {
        $result = (new ServerGlobals(['HTTPS' => 'on', 'REMOTE_ADDR' => '10.0.0.1']))->build([], []);

        $this->assertSame('', $result['REMOTE_ADDR']);
        $this->assertSame(80, $result['SERVER_PORT']);
        $this->assertSame('/', $result['REQUEST_URI']);
        $this->assertSame('GET', $result['REQUEST_METHOD']);
        $this->assertArrayNotHasKey('HTTPS', $result);
        $this->assertArrayNotHasKey('HTTP_HOST', $result);
    }

    public function testInvalidHeaderNamesAreSkipped(): void
    {
        $result = (new ServerGlobals([]))->build(['x-foo bar' => 'a', 'x.evil' => 'b', 'x-good-1' => 'c'], []);

        $this->assertSame('c', $result['HTTP_X_GOOD_1']);
        $this->assertCount(1, array_filter(array_keys($result), fn ($key) => str_starts_with($key, 'HTTP_')));
    }

    public function testHttpsIsOnlyTrustedFromTrustedProxy(): void
    {
        $serverGlobals = new ServerGlobals([], ['127.0.0.1']);
        $headers = ['x-forwarded-proto' => 'https'];

        $trusted = $serverGlobals->build($headers, ['remote_addr' => '127.0.0.1']);
        $this->assertSame('on', $trusted['HTTPS']);

        $untrusted = $serverGlobals->build($headers, ['remote_addr' => '203.0.113.7']);
        $this->assertArrayNotHasKey('HTTPS', $untrusted);
    }

    public function testForwardingHeadersAreDroppedFromUntrustedClients(): void
    {
        $serverGlobals = new ServerGlobals([], ['127.0.0.1']);
        $headers = [
            'host' => 'example.com',
            'x-forwarded-for' => '1.2.3.4',
            'X-Forwarded-Proto' => 'https',
            'client-ip' => '1.2.3.4',
            'x-real-ip' => '1.2.3.4',
            'forwarded' => 'for=1.2.3.4',
        ];

        $this->assertSame(['host' => 'example.com'], $serverGlobals->filterHeaders($headers, '203.0.113.7'));

        $result = $serverGlobals->build($headers, ['remote_addr' => '203.0.113.7']);
        $this->assertArrayNotHasKey('HTTP_X_FORWARDED_FOR', $result);
        $this->assertArrayNotHasKey('HTTP_X_FORWARDED_PROTO', $result);
        $this->assertArrayNotHasKey('HTTP_CLIENT_IP', $result);
        $this->assertArrayNotHasKey('HTTPS', $result);
    }

    public function testUnderscoreForwardingHeadersAreDroppedFromUntrustedClients(): void
    {
        $serverGlobals = new ServerGlobals([], ['127.0.0.1']);
        $headers = [
            'host' => 'example.com',
            'x_forwarded_for' => '1.2.3.4',
            'X_Forwarded_Proto' => 'https',
            'client_ip' => '1.2.3.4',
            'x_real_ip' => '1.2.3.4',
            'cf_connecting_ip' => '1.2.3.4',
        ];

        $this->assertSame(['host' => 'example.com'], $serverGlobals->filterHeaders($headers, '203.0.113.7'));

        $result = $serverGlobals->build($headers, ['remote_addr' => '203.0.113.7']);
        $this->assertArrayNotHasKey('HTTP_X_FORWARDED_FOR', $result);
        $this->assertArrayNotHasKey('HTTP_X_FORWARDED_PROTO', $result);
        $this->assertArrayNotHasKey('HTTP_CLIENT_IP', $result);
        $this->assertArrayNotHasKey('HTTP_X_REAL_IP', $result);
        $this->assertArrayNotHasKey('HTTP_CF_CONNECTING_IP', $result);
    }

    public function testRequestKeysOfBaseServerAreRemoved(): void
    {
        $serverGlobals = new ServerGlobals([
            'PATH' => '/usr/bin',
            'REDIRECT_HTTP_CONTENT_TYPE' => 'text/plain',
            'CONTENT_LENGTH' => '42',
            'QUERY_STRING' => 'boot=1',
        ]);

        $result = $serverGlobals->build([], []);
        $this->assertSame('/usr/bin', $result['PATH']);
        $this->assertArrayNotHasKey('REDIRECT_HTTP_CONTENT_TYPE', $result);
        $this->assertArrayNotHasKey('CONTENT_LENGTH', $result);
        $this->assertSame('', $result['QUERY_STRING']);
    }

    public function testContentHeadersAreMapped(): void
    {
        $result = (new ServerGlobals([]))->build(
            ['content-type' => 'application/json', 'content-length' => '17'],
            ['request_uri' => '/graphql']
        );

        $this->assertSame('application/json', $result['CONTENT_TYPE']);
        $this->assertSame('application/json', $result['REDIRECT_HTTP_CONTENT_TYPE']);
        $this->assertSame('17', $result['CONTENT_LENGTH']);
        $this->assertSame('/graphql', $result['REQUEST_URI']);
    }

    public function testForwardedProtoIsCaseInsensitive(): void
    {
        $result = (new ServerGlobals([], ['127.0.0.1']))->build(
            ['x-forwarded-proto' => 'HTTPS'],
            ['remote_addr' => '127.0.0.1']
        );

        $this->assertSame('on', $result['HTTPS']);
    }

    public function testForwardingHeadersAreKeptFromTrustedProxies(): void
    {
        $serverGlobals = new ServerGlobals([], ['127.0.0.1']);
        $headers = ['x-forwarded-for' => '1.2.3.4'];

        $this->assertSame($headers, $serverGlobals->filterHeaders($headers, '127.0.0.1'));

        $result = $serverGlobals->build($headers, ['remote_addr' => '127.0.0.1']);
        $this->assertSame('1.2.3.4', $result['HTTP_X_FORWARDED_FOR']);
    }
}
