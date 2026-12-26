<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\App;

use PHPUnit\Framework\TestCase;
use ValeApp\Domain\Shared\ValueObject\Slug;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Translation\Translator;

use function site_url;

final class SiteUrlTest extends TestCase
{
    protected function setUp(): void
    {
        // Other tests leave a locale behind; site_url() would prefix it.
        foreach ([Translator::class, DbalSettingsRepository::class] as $class) {
            (new \ReflectionProperty($class, 'instance'))->setValue(null, null);
        }
    }

    public function testStringableQueryParamRendersFlat(): void
    {
        self::assertSame(
            '/admin/posts/create?content_type=testa',
            site_url('/admin/posts/create', [], ['content_type' => new Slug('testa')]),
        );
    }

    public function testStringQueryParamUnchanged(): void
    {
        self::assertSame(
            '/admin/posts/create?content_type=testa',
            site_url('/admin/posts/create', [], ['content_type' => 'testa']),
        );
    }
}
