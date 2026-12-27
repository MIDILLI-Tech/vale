<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditContentMedia;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Media\ImageProcessor;
use ValeApp\Infrastructure\Media\MediaScanService;

final class MediaScanAuditTest extends TestCase
{
    private string $uploads;

    protected function setUp(): void
    {
        $this->uploads = sys_get_temp_dir() . '/vl_audit_media_' . bin2hex(random_bytes(6));
        mkdir($this->uploads, 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->uploads . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->uploads);
    }

    public function testSubtitleConversionDoesNotOverwriteExistingVttFile(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";
        file_put_contents($this->uploads . '/movie.srt', $srt);
        file_put_contents($this->uploads . '/movie.vtt', "WEBVTT\n\nEXISTING\n");

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $config     = [
            'upload_dir'            => $this->uploads,
            'allowed_extensions'    => ['srt', 'sub', 'vtt'],
            'allowed_mime_types'    => ['application/x-subrip', 'text/plain', 'text/vtt'],
            'file_type_map'         => [],
            'enable_image_sanitize' => true,
        ];
        $service = new MediaScanService($connection, new ImageProcessor(), $config);

        try {
            $service->sanitizeFile($this->uploads . '/movie.srt');
            self::fail('Converting movie.srt over an existing movie.vtt must be refused.');
        } catch (\RuntimeException) {
            // Expected refusal.
        }

        self::assertSame("WEBVTT\n\nEXISTING\n", (string) file_get_contents($this->uploads . '/movie.vtt'));
    }
}
