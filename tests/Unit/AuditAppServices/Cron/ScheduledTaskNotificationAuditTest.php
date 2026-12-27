<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Cron;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use ValeApp\Application\Cron\ScheduledTaskNotificationService;
use ValeApp\Application\Mail\MailService;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class ScheduledTaskNotificationAuditTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testAdminLinkDoesNotDuplicateTheSubdirectoryBasePath(): void
    {
        $_ENV['APP_URL']    = 'https://example.com/vale';
        $_SERVER['APP_URL'] = 'https://example.com/vale';
        putenv('APP_URL=https://example.com/vale');

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $mail     = new MailService(
            $this->createStub(MailInterface::class),
            $this->createStub(Twig::class),
            $settings,
            $this->createStub(Translator::class),
            $this->createStub(ThemeManager::class),
        );

        $service = new ScheduledTaskNotificationService($mail, $settings);
        $method  = new \ReflectionMethod(ScheduledTaskNotificationService::class, 'adminLink');

        self::assertSame(
            'https://example.com/vale/admin/posts',
            $method->invoke($service, '/posts'),
        );
    }
}
