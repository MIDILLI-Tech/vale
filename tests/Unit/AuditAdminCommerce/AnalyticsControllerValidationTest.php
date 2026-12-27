<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAdminCommerce;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use ValeApp\App\Controllers\Admin\AnalyticsController;
use ValeApp\Domain\Analytics\Repository\PageviewRepositoryInterface;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

final class AnalyticsControllerValidationTest extends TestCase
{
    /** @return array{controller: AnalyticsController, rendered: \ArrayObject<string, mixed>, fetched: \ArrayObject<int, array<string, mixed>>} */
    private function makeController(): array
    {
        $pageviews = $this->createStub(PageviewRepositoryInterface::class);
        $pageviews->method('countDays')->willReturn(120);
        $pageviews->method('countToday')->willReturn(12);
        $pageviews->method('countUniqueToday')->willReturn(9);
        $pageviews->method('countOnline')->willReturn(3);
        $pageviews->method('topPages')->willReturn([]);
        $pageviews->method('topReferrers')->willReturn([]);
        $pageviews->method('getSessionMetrics')->willReturn([
            'avg_duration' => 42.0,
            'bounce_rate'  => 55.0,
            'avg_pages'    => 2.5,
        ]);
        $pageviews->method('entryPages')->willReturn([]);
        $pageviews->method('exitPages')->willReturn([]);
        $pageviews->method('utmStats')->willReturn([
            'dimensions' => [],
            'has_more'   => [],
            'filters'    => [],
        ]);
        $pageviews->method('browserStats')->willReturn([]);
        $pageviews->method('deviceStats')->willReturn([]);
        $pageviews->method('countryStats')->willReturn([]);
        $pageviews->method('cityStats')->willReturn([]);
        $pageviews->method('languageStats')->willReturn([]);
        $pageviews->method('dailyStats')->willReturn([]);
        $pageviews->method('statusCodeStats')->willReturn([]);
        $pageviews->method('statusCodeCounts')->willReturn([]);
        $pageviews->method('avgDurationByPath')->willReturn([]);

        $db = $this->createStub(Connection::class);
        $db->method('fetchAllAssociative')->willReturn([]);

        $settings = $this->createStub(DbalSettingsRepository::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => match ($key) {
                'analytics_enabled' => '1',
                default             => $default,
            },
        );

        $contentTypes = $this->createStub(ContentTypeRepositoryInterface::class);
        $contentTypes->method('findActiveCustom')->willReturn([]);

        $rendered = new \ArrayObject();
        $fetched  = new \ArrayObject();
        $twig     = $this->createStub(Twig::class);
        $twig->method('render')->willReturnCallback(
            static function (Response $response, string $template, array $data = []) use ($rendered): Response {
                $rendered['template'] = $template;
                $rendered['data']     = $data;

                return $response;
            },
        );
        $twig->method('fetch')->willReturnCallback(
            static function (string $template, array $data = []) use ($fetched): string {
                $fetched[] = ['template' => $template, 'data' => $data];

                return '';
            },
        );

        return [
            'controller' => new AnalyticsController($twig, $pageviews, $settings, $db, $contentTypes),
            'rendered'   => $rendered,
            'fetched'    => $fetched,
        ];
    }

    public function testNonExistentCalendarDatesFallBackToDayRange(): void
    {
        $ctx     = $this->makeController();
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/admin/analytics')
            ->withQueryParams(['from' => '2026-11-31', 'to' => '2026-12-10']);

        $ctx['controller']->index($request, (new ResponseFactory())->createResponse());

        $data = $ctx['rendered']['data'];
        self::assertNull($data['range_from'], 'November 31 must not silently become December 1.');
        self::assertNull($data['range_to']);
    }

    public function testLongMultibyteUtmFilterIsTruncatedWithoutBreakingJson(): void
    {
        $ctx     = $this->makeController();
        $value   = str_repeat('é', 300);
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/admin/analytics/utm-panel')
            ->withQueryParams(['campaign' => $value]);

        $response = $ctx['controller']->utmPanel($request, new Response());
        $payload  = json_decode((string) $response->getBody(), true);

        self::assertIsArray($payload, 'The response must stay valid JSON for multibyte filters.');
        self::assertSame(255, mb_strlen($payload['filters']['campaign']));
    }
}
