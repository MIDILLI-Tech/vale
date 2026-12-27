<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use ValeApp\Infrastructure\Analytics\GeoIpResolver;

final class GeoIpResolverAuditTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/vl_geo_audit_' . bin2hex(random_bytes(4));
        @mkdir($this->tempDir . '/geo', 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testIp2LocationIpv6LookupAtTheNextRangeStartReturnsItsOwnRecord(): void
    {
        file_put_contents($this->tempDir . '/geo/ip2location-db1.bin', $this->ip2LocationIpv6Bin());

        $resolver = new GeoIpResolver($this->tempDir);
        $resolver->configure(GeoIpResolver::MODE_IP2LOCATION_COUNTRY);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');

        self::assertSame('US', $resolver->resolve('2001:db8::1', $request)['country'] ?? null);
        self::assertSame('DE', $resolver->resolve('2001:db8::2', $request)['country'] ?? null);
        self::assertSame('DE', $resolver->resolve('2001:db8::3', $request)['country'] ?? null);
    }

    public function testStorageDirectoryAlreadyEndingInGeoIsNotDoubled(): void
    {
        $resolver = new GeoIpResolver($this->tempDir . '/geo/');

        self::assertSame(
            $this->tempDir . '/geo/GeoLite2-City.mmdb',
            $resolver->getDatabasePath(GeoIpResolver::MODE_MAXMIND_CITY),
        );
    }

    public function testDownloadRejectsNonHttpSchemeInsteadOfReadingLocalFiles(): void
    {
        $zipPath = $this->tempDir . '/local.zip';
        $zip     = new \ZipArchive();
        self::assertTrue($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('IP2LOCATION-LITE-DB1.BIN', random_bytes(4000));
        $zip->close();

        $resolver = new GeoIpResolver($this->tempDir);
        $ok       = $resolver->downloadDatabase(GeoIpResolver::MODE_IP2LOCATION_COUNTRY, [
            'download_url' => 'file://' . $zipPath,
            'bin_file'     => 'IP2LOCATION-LITE-DB1.BIN',
        ]);

        self::assertFalse($ok);
        self::assertFileDoesNotExist($this->tempDir . '/geo/ip2location-db1.bin');
    }

    private function ip2LocationIpv6Bin(): string
    {
        $header = chr(1) . chr(1) . "\0\0\0"
            . pack('V', 0)   // IPv4 count
            . pack('V', 0)   // IPv4 base
            . pack('V', 2)   // IPv6 count
            . pack('V', 22); // IPv6 base (1-based, rows start at byte 21)
        $rows = inet_pton('2001:db8::') . pack('V', 61)
            . inet_pton('2001:db8::2') . pack('V', 64);
        $data = chr(2) . 'US' . chr(2) . 'DE';

        return str_pad($header . $rows . $data, 200, "\0");
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
