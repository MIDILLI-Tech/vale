<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\App\Middleware;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;
use ValeApp\Infrastructure\Translation\Translator;

final class MaintenancePageSiteNameTest extends TestCase
{
    private function render(string $locale, string $reason, string $message): string
    {
        $root       = dirname(__DIR__, 4);
        $loader     = new FilesystemLoader($root . '/resources/views');
        $twig       = new Environment($loader);
        $translator = new Translator($root . '/resources/lang', $locale, 'en');
        $twig->addGlobal('site_name', 'Acme Shop');
        $twig->addGlobal('seo_title_separator', ' — ');
        $twig->addFunction(new TwigFunction('__', [$translator, 'get']));
        $twig->addFunction(new TwigFunction('current_locale', [$translator, 'getLocale']));

        return $twig->render('errors/maintenance.twig', [
            'maintenance_mode_message' => $message,
            'maintenance_reason'       => $reason,
        ]);
    }

    public function testUpdatingPageUsesSiteNameAndLocalizedMessage(): void
    {
        $html = $this->render('en', 'updating', 'Vale is being updated. Please check back in a moment.');

        self::assertStringContainsString('Acme Shop is being updated. Please check back in a moment.', $html);
        self::assertStringNotContainsString('Vale is being updated', $html);
    }

    public function testUpdatingPageUsesTurkishTranslation(): void
    {
        $html = $this->render('tr', 'updating', 'Vale is being updated. Please check back in a moment.');

        self::assertStringContainsString('Acme Shop güncelleniyor. Lütfen birazdan tekrar kontrol edin.', $html);
        self::assertStringContainsString('<html lang="tr">', $html);
        self::assertStringNotContainsString('Vale is being updated', $html);
    }

    public function testRollbackPageUsesSiteName(): void
    {
        $html = $this->render('en', 'rollback', 'Vale is rolling back an update. Please check back shortly.');

        self::assertStringContainsString('Acme Shop is rolling back an update. Please check back shortly.', $html);
        self::assertStringNotContainsString('Vale is rolling back', $html);
    }

    public function testFlagMaintenanceWithoutReasonUsesLocalizedDefaultMessage(): void
    {
        $html = $this->render('tr', '', '');

        self::assertStringContainsString('Şu anda planlı bakım yapıyoruz. Lütfen kısa bir süre sonra tekrar kontrol edin.', $html);
        self::assertStringContainsString('<html lang="tr">', $html);
    }
}
