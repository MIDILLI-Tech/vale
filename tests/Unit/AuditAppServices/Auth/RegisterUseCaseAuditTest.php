<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Auth;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Auth\RegisterUseCase;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\ValueObject\Email;
use ValeApp\Domain\User\Entity\User;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;

final class RegisterUseCaseAuditTest extends TestCase
{
    public function testExistingPaidSubscriberKeepsTierWhenCreatingAnAccount(): void
    {
        $existing = new Subscriber('jane@example.com', 'tok');
        $existing->setId(9);
        $existing->setTier('gold');

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn(null);
        $users->method('save')->willReturnCallback(
            static function (User $user): User {
                $user->setId(15);
                return $user;
            },
        );

        $saved       = null;
        $subscribers = $this->createStub(SubscriberRepositoryInterface::class);
        $subscribers->method('findByEmail')->willReturn($existing);
        $subscribers->method('save')->willReturnCallback(
            static function (Subscriber $subscriber) use (&$saved): Subscriber {
                $saved = $subscriber;
                return $subscriber;
            },
        );

        $useCase = new RegisterUseCase(
            $users,
            $subscribers,
            new PasswordHasher(PASSWORD_BCRYPT, 4),
            $this->createStub(EventDispatcherInterface::class),
        );

        $useCase->execute([
            'name'                  => 'Jane',
            'email'                 => 'jane@example.com',
            'password'              => 'Str0ngPass!23',
            'password_confirmation' => 'Str0ngPass!23',
            'role'                  => 'subscriber',
        ]);

        self::assertNotNull($saved);
        self::assertSame(15, $saved->getUserId());
        self::assertSame('gold', $saved->getTier());
    }
}
