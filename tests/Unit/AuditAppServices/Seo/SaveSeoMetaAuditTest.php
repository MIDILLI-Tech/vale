<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Seo;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Seo\SaveSeoMetaUseCase;
use ValeApp\Domain\Seo\Entity\SeoMeta;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;

final class SaveSeoMetaAuditTest extends TestCase
{
    public function testUppercaseNoindexIsExcludedFromTheSitemap(): void
    {
        $repository = $this->createStub(SeoMetaRepositoryInterface::class);
        $repository->method('findByEntity')->willReturn(null);

        $saved = null;
        $repository->method('save')->willReturnCallback(
            static function (SeoMeta $seo) use (&$saved): SeoMeta {
                $saved = $seo;
                return $seo;
            },
        );

        (new SaveSeoMetaUseCase($repository))->execute('post', 7, [
            'robots' => 'NOINDEX, FOLLOW',
        ]);

        self::assertNotNull($saved);
        self::assertTrue($saved->isSitemapExcluded());
    }
}
