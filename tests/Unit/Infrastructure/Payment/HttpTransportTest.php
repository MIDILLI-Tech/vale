<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Payment;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Payment\HttpTransport;

final class HttpTransportTest extends TestCase
{
    public function testFormatStreamHeadersJoinsWrapperDataLines(): void
    {
        $ref  = new \ReflectionMethod(HttpTransport::class, 'formatStreamHeaders');
        $data = [
            'HTTP/2 200',
            'Server: cloudflare',
            'CF-Ray: abc123',
            42,
        ];

        /** @var string $result */
        $result = $ref->invoke(null, $data);

        $this->assertSame("HTTP/2 200\r\nServer: cloudflare\r\nCF-Ray: abc123\r\n42\r\n", $result);
    }

    public function testFormatStreamHeadersOnEmptyInput(): void
    {
        $ref = new \ReflectionMethod(HttpTransport::class, 'formatStreamHeaders');

        /** @var string $result */
        $result = $ref->invoke(null, []);

        $this->assertSame("\r\n", $result);
    }

    public function testFileUrlIsRejectedWithoutReadingLocalFiles(): void
    {
        $path   = sys_get_temp_dir() . '/vl_http_transport_' . bin2hex(random_bytes(6)) . '.txt';
        $secret = 'local-secret-' . bin2hex(random_bytes(8));
        file_put_contents($path, $secret);

        try {
            $result = HttpTransport::request('GET', 'file://' . $path);
        } finally {
            @unlink($path);
        }

        $this->assertFalse($result['ok']);
        $this->assertSame('', $result['body']);
        $this->assertStringNotContainsString($secret, $result['body']);
        $this->assertStringContainsString('Only http and https', $result['error']);
    }

    public function testNonHttpSchemesAreRejected(): void
    {
        foreach (['ftp://127.0.0.1/file', 'gopher://127.0.0.1/_x', 'data://text/plain,hello'] as $url) {
            $result = HttpTransport::request('GET', $url);

            $this->assertFalse($result['ok'], $url);
            $this->assertSame('', $result['body'], $url);
            $this->assertStringContainsString('Only http and https', $result['error'], $url);
        }
    }
}
