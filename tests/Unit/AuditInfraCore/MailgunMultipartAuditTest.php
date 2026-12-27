<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Mail\MailgunAdapter;

final class MailgunMultipartAuditTest extends TestCase
{
    public function testAttachmentFilenameAndMimeCannotInjectHeaders(): void
    {
        $method = new \ReflectionMethod(MailgunAdapter::class, 'buildMultipartBody');

        /** @var array{0: string, 1: string} $result */
        $result = $method->invoke(null, ['from' => 'Shop <shop@example.com>'], [[
            'name'    => "evil\"\r\nBcc: victim@example.com",
            'content' => 'data',
            'mime'    => "application/pdf\r\nBcc: victim@example.com",
        ]]);
        $body = $result[0];

        self::assertStringNotContainsString("\r\nBcc: victim@example.com", $body);
        self::assertStringContainsString('filename="evilBcc: victim@example.com"', $body);
        self::assertStringContainsString('Content-Type: application/octet-stream', $body);
    }
}
