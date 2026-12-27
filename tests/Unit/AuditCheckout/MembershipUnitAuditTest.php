<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditCheckout;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Front\MembershipCheckoutController;
use ValeApp\Application\Mail\MailService;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\ExchangeRate\ExchangeRateService;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Theme\ThemeManager;
use ValeApp\Infrastructure\Translation\Translator;

final class MembershipUnitAuditTest extends TestCase
{
    /** @param array<string, string> $values */
    private function settings(array $values = []): DbalSettingsRepository
    {
        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static function (string $key, ?string $default = null) use ($values): ?string {
                return array_key_exists($key, $values) ? $values[$key] : $default;
            }
        );

        return $settings;
    }

    /** @param array<string, mixed> $values */
    private function session(array $values = []): SessionManager
    {
        $session = $this->createStub(SessionManager::class);
        $session->method('get')->willReturnCallback(
            static function (string $key, mixed $default = null) use ($values): mixed {
                return array_key_exists($key, $values) ? $values[$key] : $default;
            }
        );

        return $session;
    }

    /** @param array<string, mixed> $props */
    private function reflectionController(array $props): MembershipCheckoutController
    {
        $reflection = new \ReflectionClass(MembershipCheckoutController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        foreach ($props as $property => $value) {
            $prop = $reflection->getProperty($property);
            $prop->setValue($controller, $value);
        }

        return $controller;
    }

    public function testUnavailableExchangeRateIsRejectedInsteadOfOneToOneFallback(): void
    {
        $settings = $this->settings([
            'currency'    => 'USD',
            'fx_provider' => 'none',
        ]);
        $controller = $this->reflectionController([
            'settings'       => $settings,
            'session'        => $this->session(['selected_currency' => 'EUR']),
            'exchangeRates'  => new ExchangeRateService($settings),
        ]);
        $method = (new \ReflectionClass(MembershipCheckoutController::class))->getMethod('fxRateFor');

        $this->expectException(\RuntimeException::class);
        $method->invoke($controller, 'EUR');
    }

    public function testBlockedCurrencyInSessionFallsBackToStoreCurrency(): void
    {
        $settings = $this->settings([
            'currency'           => 'USD',
            'allowed_currencies' => 'EUR,USD',
            'blocked_currencies' => 'EUR',
            'fx_provider'        => 'frankfurter',
            'fx_rates_base'      => 'USD',
            'fx_rates_cache'     => '{"USD":1,"EUR":0.9}',
        ]);
        $controller = $this->reflectionController([
            'settings'      => $settings,
            'session'       => $this->session(['selected_currency' => 'EUR']),
            'exchangeRates' => new ExchangeRateService($settings),
        ]);
        $method = (new \ReflectionClass(MembershipCheckoutController::class))->getMethod('orderCurrency');

        self::assertSame('USD', $method->invoke($controller));
    }

    public function testSubscriptionMailUsesSelectedCurrencySymbol(): void
    {
        $settings = $this->settings([
            'currency'             => 'USD',
            'allowed_currencies'   => 'EUR',
            'blocked_currencies'   => '',
            'fx_provider'          => 'frankfurter',
            'fx_rates_base'        => 'USD',
            'fx_rates_cache'       => '{"USD":1,"EUR":0.9}',
            'shop_currency_symbol' => '$',
            'site_email'           => '',
            'locale'               => 'en',
        ]);
        $session = $this->session(['selected_currency' => 'EUR']);

        $contexts = [];
        $twigEnv  = $this->createStub(\Twig\Environment::class);
        $twigEnv->method('render')->willReturnCallback(
            static function (string $template, array $context = []) use (&$contexts): string {
                $contexts[] = $context;
                return '';
            }
        );
        $twig = $this->createStub(Twig::class);
        $twig->method('getEnvironment')->willReturn($twigEnv);

        $translator = $this->createStub(Translator::class);
        $translator->method('getLocale')->willReturn('en');
        $translator->method('get')->willReturnCallback(
            static fn (string $key, array $replacements = []): string => strtr($key, array_map(static fn ($v): string => (string) $v, $replacements))
        );

        $mailer = new class () implements \ValeApp\Domain\Mail\Port\MailInterface {
            public function send(\ValeApp\Domain\Mail\ValueObject\MailMessage $message): void
            {
            }

            public function sendBatch(array $messages): void
            {
            }

            public function getMaxBatchSize(): int
            {
                return 50;
            }

            public function driverName(): string
            {
                return 'log';
            }
        };
        $mail   = new MailService(
            $mailer,
            $twig,
            $settings,
            $translator,
            $this->createStub(ThemeManager::class),
        );

        $db = $this->createStub(Connection::class);
        $db->method('fetchAssociative')->willReturn(['id' => 1, 'email' => 'member@example.com', 'username' => 'Member']);

        $controller = $this->reflectionController([
            'settings'      => $settings,
            'session'       => $session,
            'mailer'        => $mail,
            'users'         => $this->createStub(UserRepositoryInterface::class),
            'db'            => $db,
            'exchangeRates' => new ExchangeRateService($settings),
        ]);

        $method = (new \ReflectionClass(MembershipCheckoutController::class))->getMethod('sendSubscriptionMail');
        $method->invoke($controller, 'welcome', 1, 'Gold Plan', '2027-01-31', '9.99');

        self::assertNotEmpty($contexts);
        self::assertSame('€', $contexts[0]['currency_symbol'] ?? null);
        self::assertSame('EUR', $contexts[0]['currency'] ?? null);
    }
}
