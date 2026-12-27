<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Auth;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Auth\LoginUseCase;
use ValeApp\Domain\Roles\Repository\RoleRepositoryInterface;
use ValeApp\Domain\Shared\Exception\ValidationException;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Email;
use ValeApp\Domain\User\Entity\User;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;
use ValeApp\Infrastructure\Security\RateLimiter;
use ValeApp\Infrastructure\Session\SessionManager;

final class LoginUseCaseTest extends TestCase
{
    public function testDeactivatedUserWithTwoFactorIsRejectedBeforeChallenge(): void
    {
        $user = new User(new Email('jane@example.com'), password_hash('secret123', PASSWORD_BCRYPT), 'Jane');
        $user->setIsActive(false);
        $user->setTwoFactorEnabled(true);

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn($user);

        $useCase = new LoginUseCase(
            $users,
            new PasswordHasher(PASSWORD_BCRYPT, 4),
            new SessionManager([]),
            $this->createStub(RoleRepositoryInterface::class),
            new RateLimiter(sys_get_temp_dir() . '/vl_login_test_' . uniqid()),
            $this->createStub(SettingsRepositoryInterface::class),
            ['enabled' => false, 'lifetime' => 0],
        );

        $this->expectException(ValidationException::class);

        try {
            $useCase->execute('jane@example.com', 'secret123');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('email', $e->getErrors());
            throw $e;
        }
    }

    public function testActiveUserWithTwoFactorReceivesChallenge(): void
    {
        $user = new User(new Email('jane@example.com'), password_hash('secret123', PASSWORD_BCRYPT), 'Jane');
        $user->setIsActive(true);
        $user->setTwoFactorEnabled(true);

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn($user);

        $useCase = new LoginUseCase(
            $users,
            new PasswordHasher(PASSWORD_BCRYPT, 4),
            new SessionManager([]),
            $this->createStub(RoleRepositoryInterface::class),
            new RateLimiter(sys_get_temp_dir() . '/vl_login_test_' . uniqid()),
            $this->createStub(SettingsRepositoryInterface::class),
            ['enabled' => false, 'lifetime' => 0],
        );

        $result = $useCase->execute('jane@example.com', 'secret123');

        self::assertTrue($result['two_factor_required']);
    }

    public function testFailuresOfOneAccountAreNotResetByAnotherLogin(): void
    {
        $attacker = new User(new Email('attacker@example.com'), password_hash('own-pass', PASSWORD_BCRYPT, ['cost' => 4]), 'A');
        $attacker->setTwoFactorEnabled(true);
        $victim = new User(new Email('victim@example.com'), password_hash('secret123', PASSWORD_BCRYPT, ['cost' => 4]), 'V');
        $victim->setTwoFactorEnabled(true);

        $useCase = $this->useCaseFor(['attacker@example.com' => $attacker, 'victim@example.com' => $victim]);

        for ($i = 0; $i < 10; $i++) {
            $this->assertLoginFails($useCase, 'victim@example.com', 'guess' . $i);
            $useCase->execute('attacker@example.com', 'own-pass', false, '203.0.113.7');
        }

        // Even the right password is refused from this client now ...
        $this->assertLoginFails($useCase, 'victim@example.com', 'secret123');
        // ... while the owner on another network is not locked out.
        self::assertTrue($useCase->execute('victim@example.com', 'secret123', false, '198.51.100.4')['two_factor_required']);
    }

    public function testPendingRegistrationIsReportedAsUnverifiedNotDeactivated(): void
    {
        $user = new User(new Email('new@example.com'), password_hash('secret123', PASSWORD_BCRYPT, ['cost' => 4]), 'New');
        $user->setIsActive(false);
        $user->setVerificationToken('token');

        try {
            $this->useCaseFor(['new@example.com' => $user])->execute('new@example.com', 'secret123');
            self::fail('Unverified accounts must not log in.');
        } catch (ValidationException $e) {
            self::assertTrue($e->hasError('unverified'));
        }
    }

    public function testDummyHashCostsAsMuchAsARealOne(): void
    {
        $hasher = new PasswordHasher(PASSWORD_BCRYPT, 5);

        self::assertSame(5, password_get_info($hasher->dummyHash())['options']['cost']);
        self::assertFalse($hasher->verify('anything', $hasher->dummyHash()));
    }

    public function testManyAddressesTogetherGetFewerGuesses(): void
    {
        $victim = new User(new Email('victim@example.com'), password_hash('secret123', PASSWORD_BCRYPT, ['cost' => 4]), 'V');
        $victim->setTwoFactorEnabled(true);
        $useCase = $this->useCaseFor(['victim@example.com' => $victim]);

        $guess = static function (string $ip, string $password = 'guess') use ($useCase): string {
            try {
                $useCase->execute('victim@example.com', $password, false, $ip);

                return '';
            } catch (ValidationException $e) {
                return implode(' ', (array) ($e->getErrors()['email'] ?? []));
            }
        };

        for ($i = 0; $i < 50; $i++) {
            self::assertStringContainsString('Invalid', $guess('198.51.100.' . $i));
        }

        self::assertStringContainsString('Invalid', $guess('203.0.113.9'));
        self::assertStringContainsString('Invalid', $guess('203.0.113.9'));
        self::assertStringContainsString('Too many', $guess('203.0.113.9'));
        self::assertSame('', $guess('192.0.2.1', 'secret123'), 'The owner is not locked out.');
    }

    /** @param array<string, User> $accounts */
    private function useCaseFor(array $accounts): LoginUseCase
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturnCallback(
            static fn (Email $email): ?User => $accounts[(string) $email] ?? null,
        );

        return new LoginUseCase(
            $users,
            new PasswordHasher(PASSWORD_BCRYPT, 4),
            new SessionManager([]),
            $this->createStub(RoleRepositoryInterface::class),
            new RateLimiter(sys_get_temp_dir() . '/vl_login_test_' . uniqid()),
            $this->createStub(SettingsRepositoryInterface::class),
        );
    }

    private function assertLoginFails(LoginUseCase $useCase, string $email, string $password): void
    {
        try {
            $useCase->execute($email, $password, false, '203.0.113.7');
            self::fail('Login should have been refused.');
        } catch (ValidationException $e) {
            self::assertTrue($e->hasError('email'));
        }
    }
}
