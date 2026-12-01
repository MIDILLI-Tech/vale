<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Membership;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Membership\SignupOrderLogger;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;

final class SignupOrderLoggerTest extends TestCase
{
    public function testAFreeTrialWithoutAnOrderWritesNothing(): void
    {
        $logs = $this->createMock(OrderLogRepositoryInterface::class);
        $logs->expects(self::never())->method('add');

        (new SignupOrderLogger($logs))->log(null, 'Subscription created via PayPal.', 7, 'jane');
    }

    public function testAnOrderedSignupWritesTheOrderLog(): void
    {
        $logs = $this->createMock(OrderLogRepositoryInterface::class);
        $logs->expects(self::once())->method('add')->with(
            42,
            'order_created',
            'Subscription created via PayPal.',
            'system',
            7,
            'jane',
        );

        (new SignupOrderLogger($logs))->log(42, 'Subscription created via PayPal.', 7, 'jane');
    }

    public function testSignupsStillSucceedWithoutAnOrderLogRepository(): void
    {
        (new SignupOrderLogger())->log(42, 'Subscription created via PayPal.', 7, 'jane');
        (new SignupOrderLogger())->log(null, 'Subscription created via PayPal.', 7, 'jane');

        self::assertTrue(true);
    }
}
