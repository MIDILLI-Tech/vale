<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Cron;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use ValeApp\Application\Cron\CronService;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Newsletter\AutomationService;
use ValeApp\Application\Newsletter\NewsletterService;
use ValeApp\Application\Shop\AbandonedCartService;
use ValeApp\Application\Update\UpdateService;
use ValeApp\Domain\Analytics\Repository\PageviewRepositoryInterface;
use ValeApp\Domain\Comment\Repository\CommentRepositoryInterface;
use ValeApp\Domain\Consent\Repository\ConsentRepositoryInterface;
use ValeApp\Domain\Content\Repository\CategoryRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Content\Repository\TagRepositoryInterface;
use ValeApp\Domain\Form\Repository\FormRepositoryInterface;
use ValeApp\Domain\Mail\Port\MailInterface;
use ValeApp\Domain\Media\Repository\MediaRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\AutomationRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\CampaignRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Domain\Shop\Repository\WithdrawalRequestRepositoryInterface;
use ValeApp\Infrastructure\ExchangeRate\ExchangeRateService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Security\Encrypter;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

/**
 * applyRetention() must honour every configured window, clamp the minimums,
 * skip disabled (0-day) windows and never let one failing repository stop the
 * rest of the sweep.
 */
final class CronServiceRetentionTest extends TestCase
{
    /**
     * @param array<string, string> $values
     */
    private function settingsStub(array $values = []): SettingsRepositoryInterface
    {
        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $values[$key] ?? $default,
        );
        $settings->method('bool')->willReturnCallback(
            static fn (string $key, bool $default = false): bool => (bool) ($values[$key] ?? $default),
        );

        return $settings;
    }

    private function buildService(
        SettingsRepositoryInterface $settings,
        ?PageviewRepositoryInterface $pageviews = null,
        ?ConsentRepositoryInterface $consentLog = null,
        ?CommentRepositoryInterface $comments = null,
        ?FormRepositoryInterface $forms = null,
        ?WithdrawalRequestRepositoryInterface $withdrawals = null,
        ?AbandonedCartService $carts = null,
    ): CronService {
        $posts     = $this->createStub(PostRepositoryInterface::class);
        $campaigns = $this->createStub(CampaignRepositoryInterface::class);

        $automations = new AutomationService(
            $this->createStub(AutomationRepositoryInterface::class),
            $this->createStub(SubscriberRepositoryInterface::class),
            $this->createStub(MailInterface::class),
            $this->createStub(OrderRepositoryInterface::class),
            'https://example.com',
        );

        $newsletter = new NewsletterService(
            $this->createStub(MailInterface::class),
            $campaigns,
            $this->createStub(SubscriberRepositoryInterface::class),
            $this->createStub(CouponRepositoryInterface::class),
            $posts,
            $this->createStub(CategoryRepositoryInterface::class),
            $this->createStub(TagRepositoryInterface::class),
            $this->createStub(MediaRepositoryInterface::class),
            'https://example.com',
        );

        return new CronService(
            $newsletter,
            $automations,
            $campaigns,
            $posts,
            $this->createStub(ProductRepositoryInterface::class),
            new ExchangeRateService(
                new DbalSettingsRepository(
                    $this->createStub(Connection::class),
                    $this->createStub(Encrypter::class),
                ),
            ),
            $settings,
            new UpdateService(
                $this->createStub(SettingsRepositoryInterface::class),
                sys_get_temp_dir(),
                'https://example.com/manifest.json',
            ),
            pageviews: $pageviews,
            consentLog: $consentLog,
            comments: $comments,
            forms: $forms,
            withdrawals: $withdrawals,
            abandonedCartService: $carts,
        );
    }

    private function mailService(SettingsRepositoryInterface $settings): MailService
    {
        return new MailService(
            $this->createStub(MailInterface::class),
            $this->createStub(Twig::class),
            $settings,
            $this->createStub(Translator::class),
            $this->createStub(ThemeManager::class),
        );
    }

    public function testApplyRetentionUsesEveryConfiguredWindow(): void
    {
        $calls    = [];
        $settings = $this->settingsStub([
            'analytics_retention_days'       => '10',
            'consent_log_retention_days'     => '90',
            'comment_retention_days'         => '30',
            'comment_spam_retention_days'    => '60',
            'form_submission_retention_days' => '45',
            'abandoned_cart_retention_days'  => '15',
            'withdrawal_retention_days'      => '120',
        ]);

        $pageviews = $this->createStub(PageviewRepositoryInterface::class);
        $pageviews->method('deleteOlderThan')->willReturnCallback(
            static function (DateTimeImmutable $before) use (&$calls): int {
                $calls['pageviews'] = $before;
                return 5;
            },
        );

        $consent = $this->createStub(ConsentRepositoryInterface::class);
        $consent->method('pruneOlderThan')->willReturnCallback(
            static function (int $days) use (&$calls): int {
                $calls['consent'] = $days;
                return 7;
            },
        );

        $comments = $this->createStub(CommentRepositoryInterface::class);
        $comments->method('anonymizeOlderThan')->willReturnCallback(
            static function (array $statuses, DateTimeImmutable $before) use (&$calls): int {
                $calls['anonymize'] = ['statuses' => $statuses, 'before' => $before];
                return 3;
            },
        );
        $comments->method('deleteOlderThan')->willReturnCallback(
            static function (string $status, DateTimeImmutable $before) use (&$calls): int {
                $calls['comment_delete'][$status] = $before;
                return $status === 'spam' ? 2 : 1;
            },
        );

        $forms = $this->createStub(FormRepositoryInterface::class);
        $forms->method('deleteSubmissionsOlderThan')->willReturnCallback(
            static function (DateTimeImmutable $before) use (&$calls): int {
                $calls['forms'] = $before;
                return 4;
            },
        );

        $withdrawals = $this->createStub(WithdrawalRequestRepositoryInterface::class);
        $withdrawals->method('deleteOlderThan')->willReturnCallback(
            static function (DateTimeImmutable $before) use (&$calls): int {
                $calls['withdrawals'] = $before;
                return 6;
            },
        );

        $cartCutoff = null;
        $db         = $this->createMock(Connection::class);
        $db->expects($this->once())->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$cartCutoff): int {
                $cartCutoff = $params[0] ?? null;
                return 2;
            },
        );
        $carts = new AbandonedCartService($db, $this->mailService($settings), $settings);

        $result = $this->buildService($settings, $pageviews, $consent, $comments, $forms, $withdrawals, $carts)
            ->applyRetention();

        self::assertSame(5, $result['pageviews_purged']);
        self::assertSame(7, $result['consent_log_purged']);
        self::assertSame(3, $result['comments_anonymized']);
        self::assertSame(3, $result['comments_purged']);
        self::assertSame(4, $result['form_submissions_purged']);
        self::assertSame(2, $result['abandoned_carts_purged']);
        self::assertSame(6, $result['withdrawal_requests_purged']);

        self::assertSame((new DateTimeImmutable('-10 days'))->format('Y-m-d'), $calls['pageviews']->format('Y-m-d'));
        self::assertSame(90, $calls['consent']);
        self::assertSame(['approved', 'pending'], $calls['anonymize']['statuses']);
        self::assertSame((new DateTimeImmutable('-30 days'))->format('Y-m-d'), $calls['anonymize']['before']->format('Y-m-d'));
        self::assertArrayHasKey('spam', $calls['comment_delete']);
        self::assertArrayHasKey('trash', $calls['comment_delete']);
        self::assertSame((new DateTimeImmutable('-60 days'))->format('Y-m-d'), $calls['comment_delete']['spam']->format('Y-m-d'));
        self::assertSame((new DateTimeImmutable('-45 days'))->format('Y-m-d'), $calls['forms']->format('Y-m-d'));
        self::assertSame((new DateTimeImmutable('-120 days'))->format('Y-m-d'), $calls['withdrawals']->format('Y-m-d'));
        self::assertSame(
            (new DateTimeImmutable('-15 days'))->format('Y-m-d'),
            (new DateTimeImmutable((string) $cartCutoff))->format('Y-m-d'),
        );
    }

    public function testApplyRetentionSkipsDisabledWindowsAndClampsMinimums(): void
    {
        $calls    = [];
        $settings = $this->settingsStub([
            'analytics_retention_days'   => '0',
            'consent_log_retention_days' => '0',
        ]);

        $pageviews = $this->createStub(PageviewRepositoryInterface::class);
        $pageviews->method('deleteOlderThan')->willReturnCallback(
            static function (DateTimeImmutable $before) use (&$calls): int {
                $calls['pageviews'] = $before;
                return 0;
            },
        );

        $consent = $this->createStub(ConsentRepositoryInterface::class);
        $consent->method('pruneOlderThan')->willReturnCallback(
            static function (int $days) use (&$calls): int {
                $calls['consent'] = $days;
                return 0;
            },
        );

        $comments = $this->createStub(CommentRepositoryInterface::class);
        $comments->method('anonymizeOlderThan')->willReturnCallback(
            static function () use (&$calls): int {
                $calls['comments'] = true;
                return 0;
            },
        );
        $comments->method('deleteOlderThan')->willReturnCallback(
            static function () use (&$calls): int {
                $calls['comments'] = true;
                return 0;
            },
        );

        $forms = $this->createStub(FormRepositoryInterface::class);
        $forms->method('deleteSubmissionsOlderThan')->willReturnCallback(
            static function () use (&$calls): int {
                $calls['forms'] = true;
                return 0;
            },
        );

        $withdrawals = $this->createStub(WithdrawalRequestRepositoryInterface::class);
        $withdrawals->method('deleteOlderThan')->willReturnCallback(
            static function () use (&$calls): int {
                $calls['withdrawals'] = true;
                return 0;
            },
        );

        $result = $this->buildService($settings, $pageviews, $consent, $comments, $forms, $withdrawals)
            ->applyRetention();

        self::assertArrayNotHasKey('comments', $calls);
        self::assertArrayNotHasKey('forms', $calls);
        self::assertArrayNotHasKey('withdrawals', $calls);

        self::assertSame((new DateTimeImmutable('-1 days'))->format('Y-m-d'), $calls['pageviews']->format('Y-m-d'));
        self::assertSame(30, $calls['consent'], 'The consent log is never pruned inside its 30-day minimum.');

        self::assertSame(0, $result['pageviews_purged']);
        self::assertSame(0, $result['consent_log_purged']);
        self::assertArrayNotHasKey('comments_anonymized', $result);
        self::assertArrayNotHasKey('comments_purged', $result);
        self::assertArrayNotHasKey('form_submissions_purged', $result);
        self::assertArrayNotHasKey('withdrawal_requests_purged', $result);
    }

    public function testApplyRetentionKeepsRunningAfterAFailingRepository(): void
    {
        $settings = $this->settingsStub([
            'analytics_retention_days'        => '10',
            'consent_log_retention_days'      => '90',
            'comment_retention_days'          => '30',
            'form_submission_retention_days'  => '45',
            'withdrawal_retention_days'       => '120',
        ]);

        $pageviews = $this->createStub(PageviewRepositoryInterface::class);
        $pageviews->method('deleteOlderThan')->willThrowException(new \RuntimeException('analytics gone'));

        $consent = $this->createStub(ConsentRepositoryInterface::class);
        $consent->method('pruneOlderThan')->willReturn(4);

        $comments = $this->createStub(CommentRepositoryInterface::class);
        $comments->method('anonymizeOlderThan')->willThrowException(new \RuntimeException('comments gone'));

        $forms = $this->createStub(FormRepositoryInterface::class);
        $forms->method('deleteSubmissionsOlderThan')->willReturn(3);

        $withdrawals = $this->createStub(WithdrawalRequestRepositoryInterface::class);
        $withdrawals->method('deleteOlderThan')->willThrowException(new \RuntimeException('withdrawals gone'));

        $result = $this->buildService($settings, $pageviews, $consent, $comments, $forms, null, null)
            ->applyRetention();

        self::assertSame(['consent_log_purged' => 4, 'form_submissions_purged' => 3], $result);
    }
}
