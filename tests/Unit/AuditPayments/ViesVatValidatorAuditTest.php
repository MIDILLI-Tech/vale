<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditPayments;

use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use ValeApp\Domain\Shop\ValueObject\VatNumber;
use ValeApp\Infrastructure\Http\SafeRemoteFetcher;
use ValeApp\Infrastructure\Tax\ViesVatValidator;

final class ViesVatValidatorAuditTest extends TestCase
{
    public function testGreekVatNumberIsSentToViesWithTheElCountryCode(): void
    {
        $requestedUrl = null;
        $cache        = $this->createStub(CacheInterface::class);
        $cache->method('get')->willReturn(null);
        $cache->method('set')->willReturn(true);

        $validator = new ViesVatValidator(
            new SafeRemoteFetcher(static function (string $url) use (&$requestedUrl): array {
                $requestedUrl = $url;

                return self::streamResponse(['isValid' => true, 'name' => 'GREEK COMPANY']);
            }),
            $cache,
        );

        $vat = VatNumber::fromString('GR123456789');
        self::assertNotNull($vat);

        self::assertTrue($validator->validate($vat)->isValid());
        self::assertStringContainsString('/ms/EL/vat/123456789', (string) $requestedUrl);
    }

    public function testMemberStateOutageIsReportedAsUnavailableNotInvalid(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('get')->willReturn(null);
        $cache->method('set')->willReturn(true);

        $validator = new ViesVatValidator(
            new SafeRemoteFetcher(static fn (): array => self::streamResponse([
                'isValid'   => false,
                'userError' => 'MS_UNAVAILABLE',
            ])),
            $cache,
        );

        $vat = VatNumber::fromString('DE123456789');
        self::assertNotNull($vat);

        $result = $validator->validate($vat);
        self::assertTrue($result->isUnavailable(), 'A member state outage must fall back to charging VAT.');
        self::assertFalse($result->isInvalid());
    }

    /**
     * @param array<string, mixed> $data
     * @return array{status: int, location: ?string, headers: list<string>, stream: resource}
     */
    private static function streamResponse(array $data): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, json_encode($data, JSON_THROW_ON_ERROR));
        rewind($stream);

        return ['status' => 200, 'location' => null, 'headers' => [], 'stream' => $stream];
    }
}
