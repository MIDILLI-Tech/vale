<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Security;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Security\PrivateNetworkGuard;

final class PrivateNetworkGuardTest extends TestCase
{
    protected function setUp(): void
    {
        $this->setTrustedHosts(null);
    }

    protected function tearDown(): void
    {
        $this->setTrustedHosts(null);
    }

    private function setTrustedHosts(?string $value): void
    {
        if ($value === null) {
            putenv('TRUSTED_OUTBOUND_HOSTS');
            unset($_ENV['TRUSTED_OUTBOUND_HOSTS'], $_SERVER['TRUSTED_OUTBOUND_HOSTS']);
            return;
        }

        putenv('TRUSTED_OUTBOUND_HOSTS=' . $value);
        $_ENV['TRUSTED_OUTBOUND_HOSTS']    = $value;
        $_SERVER['TRUSTED_OUTBOUND_HOSTS'] = $value;
    }

    public function testPrivateAndLocalHostsAreBlockedByDefault(): void
    {
        self::assertTrue(PrivateNetworkGuard::isPrivateHost('http://localhost/hook'));
        self::assertTrue(PrivateNetworkGuard::isPrivateHost('http://192.168.178.136/hook'));
        self::assertTrue(PrivateNetworkGuard::isPrivateHost('http://127.0.0.1/hook'));
        self::assertTrue(PrivateNetworkGuard::isPrivateHost('http://router.local/hook'));
    }

    public function testPublicAddressIsAllowedByDefault(): void
    {
        self::assertFalse(PrivateNetworkGuard::isPrivateHost('https://8.8.8.8/hook'));
    }

    public function testReservedRangesMissedByFilterVarAreBlocked(): void
    {
        foreach (['100.64.0.1', '192.0.0.8', '198.18.0.1', '224.0.0.1', '[::1]', '[::ffff:127.0.0.1]', '[64:ff9b::a00:1]', '[2002:7f00:1::]', '[ff02::1]'] as $host) {
            self::assertTrue(PrivateNetworkGuard::isPrivateHost('http://' . $host . '/hook'), $host);
        }

        self::assertFalse(PrivateNetworkGuard::isPrivateHost('https://100.128.0.1/hook'));
        self::assertFalse(PrivateNetworkGuard::isPrivateHost('https://[2606:4700:4700::1111]/hook'));
    }

    public function testTrustedHostBypassesPrivateBlock(): void
    {
        $this->setTrustedHosts('hooks.example.test');

        $url = 'https://hooks.example.test/orders/paid';
        self::assertFalse(PrivateNetworkGuard::isPrivateHost($url));
        self::assertFalse(PrivateNetworkGuard::isPrivateHost('https://HOOKS.EXAMPLE.TEST./hook'));
    }

    public function testTrustedHostListIsCommaSeparatedAndAcceptsFullUrls(): void
    {
        $this->setTrustedHosts(
            'hooks.example.test, https://internal.example.com:8443/hook'
        );

        $trusted = PrivateNetworkGuard::trustedHosts();
        self::assertSame(['hooks.example.test', 'internal.example.com'], $trusted);
        self::assertFalse(PrivateNetworkGuard::isPrivateHost('http://internal.example.com/hook'));
    }

    public function testTrustedHostDoesNotMatchLookalikeHosts(): void
    {
        $this->setTrustedHosts('hooks.example.test');

        self::assertTrue(
            PrivateNetworkGuard::isPrivateHost('https://evil-hooks.example.test/hook')
        );
        self::assertTrue(
            PrivateNetworkGuard::isPrivateHost('https://hooks.example.test.evil.example/hook')
        );
    }

    public function testLocalhostCanBeTrustedExplicitly(): void
    {
        $this->setTrustedHosts('localhost');

        self::assertFalse(PrivateNetworkGuard::isPrivateHost('http://localhost:8080/hook'));
    }
}
