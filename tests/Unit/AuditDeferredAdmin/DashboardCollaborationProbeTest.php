<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditDeferredAdmin;

use PHPUnit\Framework\TestCase;
use ValeApp\App\Controllers\Admin\DashboardController;

final class DashboardCollaborationProbeTest extends TestCase
{
    /** @return array{host: string, port: int}|null */
    private function resolve(string $url): ?array
    {
        $method = new \ReflectionMethod(DashboardController::class, 'resolveProbeTarget');

        /** @var array{host: string, port: int}|null $result */
        $result = $method->invoke(null, $url);

        return $result;
    }

    public function testHttpsAndWssUsePort443ByDefault(): void
    {
        self::assertSame(['host' => 'collab.example.com', 'port' => 443], $this->resolve('https://collab.example.com'));
        self::assertSame(['host' => 'collab.example.com', 'port' => 443], $this->resolve('wss://collab.example.com'));
        self::assertSame(['host' => 'collab.example.com', 'port' => 8443], $this->resolve('https://collab.example.com:8443'));
    }

    public function testWsAndHttpUsePort80ByDefault(): void
    {
        self::assertSame(['host' => 'collab.example.com', 'port' => 80], $this->resolve('ws://collab.example.com'));
        self::assertSame(['host' => 'collab.example.com', 'port' => 80], $this->resolve('http://collab.example.com'));
        self::assertSame(['host' => 'collab.example.com', 'port' => 9000], $this->resolve('ws://collab.example.com:9000'));
    }

    public function testInvalidOrUnsupportedUrlHasNoTarget(): void
    {
        self::assertNull($this->resolve(''));
        self::assertNull($this->resolve('avalanche://collab.example.com'));
        self::assertNull($this->resolve('https:///no-host'));
    }
}
