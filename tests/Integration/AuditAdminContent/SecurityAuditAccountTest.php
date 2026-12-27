<?php

declare(strict_types=1);

namespace ValeApp\Tests\Integration\AuditAdminContent;

use PHPUnit\Framework\Attributes\CoversNothing;
use Slim\Psr7\Factory\ServerRequestFactory;
use ValeApp\App\Controllers\Front\AccountController;
use ValeApp\App\Middleware\TwoFactorForcedMiddleware;
use ValeApp\Domain\Shop\Entity\Coupon;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Persistence\CouponHoldStore;
use ValeApp\Infrastructure\Persistence\DbalOrderRepository;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;

#[CoversNothing]
final class SecurityAuditAccountTest extends AdminContentTestCase
{
    public function testTheTwoFactorSecretBelongsToTheSessionThatSetsItUp(): void
    {
        $userId = $this->createUser();
        $this->db->update(VL_DB_PREFIX . 'users', ['two_factor_secret' => 'KNOWNTOSOMEBODY2'], ['id' => $userId]);
        $this->login($userId, 'subscriber');

        $first = (string) $this->send('GET', '/account/two-factor/setup')->getBody();
        self::assertStringNotContainsString('KNOWNTOSOMEBODY2', $first);
        $secret = $_SESSION['two_factor_setup_secret'] ?? '';
        self::assertNotSame('', $secret);
        self::assertStringContainsString($secret, $first);

        $this->send('GET', '/account/two-factor/setup');
        self::assertSame($secret, $_SESSION['two_factor_setup_secret'], 'Stable while the same session sets it up.');

        $this->login($userId, 'subscriber');
        $this->send('GET', '/account/two-factor/setup');
        self::assertNotSame($secret, $_SESSION['two_factor_setup_secret']);
    }

    public function testRecordsFoundByAddressNeedAConfirmedAddress(): void
    {
        $userId = $this->createUser();
        $email  = (string) $this->db->fetchOne('SELECT email FROM ' . VL_DB_PREFIX . 'users WHERE id = ?', [$userId]);
        $this->insertSubmission($this->insertForm('Contact', 'export-' . bin2hex(random_bytes(3))), $email);

        $controller = $this->app->getContainer()->get(AccountController::class);
        $gather     = new \ReflectionMethod($controller, 'gatherUserData');
        $export     = fn (): array => $gather->invoke($controller, $this->app->getContainer()->get(UserRepositoryInterface::class)->findById($userId));

        self::assertSame([], $export()['forms']);
        $this->db->update(VL_DB_PREFIX . 'users', ['email_verified_at' => date('Y-m-d H:i:s')], ['id' => $userId]);
        self::assertCount(1, $export()['forms']);
    }

    public function testForcedTwoFactorReachesSessionsThatAreAlreadyOpen(): void
    {
        $settings = $this->app->getContainer()->get(DbalSettingsRepository::class);
        $settings->set('two_factor_forced_global', '1');
        try {
            $userId  = $this->createUser();
            $handler = $this->createStub(\Psr\Http\Server\RequestHandlerInterface::class);
            $handler->method('handle')->willReturn(new \Slim\Psr7\Response(200));
            $request = (new ServerRequestFactory())->createServerRequest('GET', '/account/profile');
            $visit   = fn (): int => $this->app->getContainer()->get(TwoFactorForcedMiddleware::class)->process($request, $handler)->getStatusCode();

            $this->login($userId, 'subscriber');
            self::assertSame(302, $visit());

            $this->db->update(VL_DB_PREFIX . 'users', ['two_factor_enabled' => 1], ['id' => $userId]);
            $this->login($userId, 'subscriber');
            self::assertSame(200, $visit());

            $_SESSION = [];
            self::assertSame(200, $visit());
        } finally {
            $settings->set('two_factor_forced_global', '0');
        }
    }

    public function testTheLastUseOfACouponIsHeldForOneCustomer(): void
    {
        $this->db->insert(VL_DB_PREFIX . 'coupons', [
            'code' => 'LASTONE', 'type' => 'percent', 'amount' => 50, 'max_uses' => 1, 'uses_count' => 0, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $coupon = new Coupon('LASTONE', 'percent', 50.0);
        $coupon->setId((int) $this->db->lastInsertId());
        $coupon->setMaxUses(1);
        [$ann, $bob] = [$this->createUser(), $this->createUser()];
        $holds       = new CouponHoldStore($this->db);

        self::assertTrue($holds->hold($coupon, $ann, 3600));
        self::assertTrue($holds->hold($coupon, $ann, 3600), 'Starting again keeps the hold.');
        self::assertFalse($holds->hold($coupon, $bob, 3600));

        $holds->release('LASTONE', $ann);
        self::assertTrue($holds->hold($coupon, $bob, -1));
        self::assertTrue($holds->hold($coupon, $ann, 3600), 'An expired hold does not count.');

        $holds->release('LASTONE', $ann);
        $this->db->update(VL_DB_PREFIX . 'coupons', ['uses_count' => 1], ['code' => 'LASTONE']);
        self::assertFalse($holds->hold($coupon, $ann, 3600));
    }

    public function testAPaidOrderOnHoldIsNotClaimedAgain(): void
    {
        $orders = $this->app->getContainer()->get(DbalOrderRepository::class);
        $insert = function (?string $paidAt): int {
            $this->db->insert(VL_DB_PREFIX . 'orders', [
                'order_number' => 'ORD-' . bin2hex(random_bytes(4)),
                'status'       => 'on-hold',
                'subtotal'     => 10,
                'total'        => 10,
                'currency'     => 'EUR',
                'billing'      => '{}',
                'paid_at'      => $paidAt,
                'created_at'   => date('Y-m-d H:i:s'),
            ]);

            return (int) $this->db->lastInsertId();
        };
        $claim = static fn (int $id): bool => $orders->claimPayment($id, 'completed', 'tx', ['pending', 'on-hold']);

        self::assertFalse($claim($insert('2026-01-01 10:00:00')));
        self::assertTrue($claim($insert(null)), 'A bank transfer waits on hold and is still payable.');

        $id = $insert(null);
        self::assertTrue($orders->claimStatus($id, 'on-hold', 'refund_requested'));
        self::assertFalse($orders->claimStatus($id, 'on-hold', 'refund_requested'), 'Only one request wins.');
    }
}
