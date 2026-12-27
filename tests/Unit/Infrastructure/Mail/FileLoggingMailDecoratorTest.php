<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Mail;

use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Mail\ValueObject\MailMessage;
use ValeApp\Infrastructure\Mail\FileLoggingMailDecorator;

final class FileLoggingMailDecoratorTest extends TestCase
{
    public function testTheLogDoesNotKeepUsableLinks(): void
    {
        $dir   = sys_get_temp_dir() . '/vl_maillog_' . bin2hex(random_bytes(4));
        $token = bin2hex(random_bytes(32));
        $sent  = [];
        $inner = $this->createStub(MailInterface::class);
        $inner->method('sendBatch')->willReturnCallback(static function (array $messages) use (&$sent): void {
            $sent = $messages;
        });

        try {
            (new FileLoggingMailDecorator($inner, $dir))->send(new MailMessage(
                to: 'a@example.com',
                subject: 'Reset',
                htmlBody: '<a href="https://shop.example/reset-password/' . $token . '">Reset</a> <p style="color:#334155">Order 1234567890</p>',
            ));
            $log = (string) file_get_contents($dir . '/mail.log');
        } finally {
            @unlink($dir . '/mail.log');
            @rmdir($dir);
        }

        self::assertStringContainsString($token, $sent[0]->htmlBody);
        self::assertStringNotContainsString($token, $log);
        self::assertStringContainsString('/reset-password/[hidden]', $log);
        self::assertStringContainsString('#334155', $log);
        self::assertStringContainsString('1234567890', $log);
    }
}
