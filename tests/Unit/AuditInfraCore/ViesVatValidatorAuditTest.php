<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditInfraCore;

use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use ValeApp\Domain\Shop\ValueObject\VatNumber;
use ValeApp\Infrastructure\Http\SafeRemoteFetcher;
use ValeApp\Infrastructure\Tax\ViesVatValidator;

final class ViesVatValidatorAuditTest extends TestCase
{
    public function testInvalidAnswerWithInvalidUserErrorIsReportedAsInvalid(): void
    {
        $validator = $this->makeValidator(['isValid' => false, 'userError' => 'INVALID']);

        $result = $validator->validate($this->vat('DE123456789'));

        self::assertTrue($result->isInvalid());
    }

    public function testMemberStateOutageIsStillUnavailable(): void
    {
        $validator = $this->makeValidator(['isValid' => false, 'userError' => 'MS_UNAVAILABLE']);

        self::assertTrue($validator->validate($this->vat('DE123456789'))->isUnavailable());
    }

    public function testUndisclosedTraderNamePlaceholderBecomesNull(): void
    {
        $validator = $this->makeValidator(['isValid' => true, 'userError' => 'VALID', 'name' => '---']);

        $result = $validator->validate($this->vat('DE123456789'));

        self::assertTrue($result->isValid());
        self::assertNull($result->traderName());
    }

    /** @param array<string, mixed> $data */
    private function makeValidator(array $data): ViesVatValidator
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('get')->willReturn(null);
        $cache->method('set')->willReturn(true);

        $opener = static function () use ($data): array {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, json_encode($data, JSON_THROW_ON_ERROR));
            rewind($stream);

            return ['status' => 200, 'location' => null, 'headers' => [], 'stream' => $stream];
        };

        return new ViesVatValidator(new SafeRemoteFetcher($opener), $cache);
    }

    private function vat(string $number): VatNumber
    {
        $vat = VatNumber::fromString($number);
        self::assertNotNull($vat);

        return $vat;
    }
}
