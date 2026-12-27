<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\App\Helpers;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

final class ClientIpTest extends TestCase
{
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->envBackup = $_ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
        parent::tearDown();
    }

    public function testIsTrustedProxyMatchingExactIp(): void
    {
        self::assertTrue(vl_is_trusted_proxy('10.0.0.1', '10.0.0.1'));
        self::assertFalse(vl_is_trusted_proxy('10.0.0.2', '10.0.0.1'));
    }

    public function testIsTrustedProxyMatchingWildcards(): void
    {
        self::assertTrue(vl_is_trusted_proxy('192.168.1.50', '*'));
        self::assertTrue(vl_is_trusted_proxy('10.0.0.5', '0.0.0.0/0'));
        self::assertTrue(vl_is_trusted_proxy('2001:db8::1', '::/0'));
    }

    public function testIsTrustedProxyMatchingIpv4Cidr(): void
    {
        $config = '127.0.0.1, 10.0.0.0/8, 172.16.0.0/12';

        self::assertTrue(vl_is_trusted_proxy('127.0.0.1', $config));
        self::assertTrue(vl_is_trusted_proxy('10.255.0.1', $config));
        self::assertTrue(vl_is_trusted_proxy('172.16.5.10', $config));

        self::assertFalse(vl_is_trusted_proxy('203.0.113.195', $config));
        self::assertFalse(vl_is_trusted_proxy('172.32.0.1', $config));
    }

    public function testIsTrustedProxyMatchingIpv6Cidr(): void
    {
        $config = '2001:db8::/32';

        self::assertTrue(vl_is_trusted_proxy('2001:db8::1', $config));
        self::assertTrue(vl_is_trusted_proxy('2001:db8:ffff:ffff::1', $config));
        self::assertFalse(vl_is_trusted_proxy('2001:db9::1', $config));
    }

    public function testClientIpIgnoresHeadersFromUntrustedConnection(): void
    {
        $_ENV['TRUSTED_PROXIES'] = '10.0.0.0/8, 127.0.0.1';

        $request = $this->createStubRequest('203.0.113.50', [
            'CF-Connecting-IP' => '1.1.1.1',
            'X-Forwarded-For'  => '2.2.2.2',
        ]);

        // Untrusted connection (203.0.113.50 is not in TRUSTED_PROXIES) must return REMOTE_ADDR
        self::assertSame('203.0.113.50', vl_client_ip($request));
    }

    public function testClientIpParsesHeadersFromTrustedConnection(): void
    {
        $_ENV['TRUSTED_PROXIES'] = '10.0.0.0/8';
        unset($_ENV['TRUST_CLOUDFLARE'], $_SERVER['TRUST_CLOUDFLARE']);

        $request1 = $this->createStubRequest('10.0.0.1', [
            'CF-Connecting-IP' => '198.51.100.10',
            'X-Forwarded-For'  => '198.51.100.20',
        ]);
        // Any other proxy passes the client's own CF-Connecting-IP on unchanged.
        self::assertSame('198.51.100.20', vl_client_ip($request1));

        $_ENV['TRUST_CLOUDFLARE'] = '1';
        self::assertSame('198.51.100.10', vl_client_ip($request1));

        $_ENV['TRUSTED_PROXIES'] = '172.16.0.0/12';
        self::assertSame('10.0.0.1', vl_client_ip($request1), 'The variable alone must not open the header to everybody.');
        $_ENV['TRUSTED_PROXIES'] = '10.0.0.0/8';

        $request2 = $this->createStubRequest('10.0.0.1', [
            'X-Forwarded-For' => '198.51.100.20, 10.0.0.1',
        ]);
        // Falls back to first client IP in X-Forwarded-For
        self::assertSame('198.51.100.20', vl_client_ip($request2));
    }

    public function testClientIpIgnoresForgedLeadingForwardedEntry(): void
    {
        $_ENV['TRUSTED_PROXIES'] = '10.0.0.0/8';

        // The client sent "1.2.3.4" itself, the proxy appended the real peer.
        $request = $this->createStubRequest('10.0.0.1', [
            'X-Forwarded-For' => '1.2.3.4, 198.51.100.20, 10.0.0.9',
        ]);

        self::assertSame('198.51.100.20', vl_client_ip($request));
    }

    public function testClientIpFallbackWhenNoHeadersPresent(): void
    {
        $_ENV['TRUSTED_PROXIES'] = '*';

        $request = $this->createStubRequest('192.168.1.100', []);

        self::assertSame('192.168.1.100', vl_client_ip($request));
    }

    private function createStubRequest(string $remoteAddr, array $headers): ServerRequestInterface
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getServerParams')->willReturn(['REMOTE_ADDR' => $remoteAddr]);

        $request->method('getHeaderLine')->willReturnCallback(function (string $name) use ($headers): string {
            foreach ($headers as $k => $v) {
                if (strcasecmp($k, $name) === 0) {
                    return (string) $v;
                }
            }
            return '';
        });

        return $request;
    }
}
