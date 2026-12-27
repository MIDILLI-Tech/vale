<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\AuditAppServices\Auth;

use PHPUnit\Framework\TestCase;
use ValeApp\Application\Auth\LoginUseCase;
use ValeApp\Domain\Roles\Repository\RoleRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Email;
use ValeApp\Domain\User\Entity\User;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;
use ValeApp\Infrastructure\Security\RateLimiter;
use ValeApp\Infrastructure\Session\SessionManager;

final class LoginUseCaseAuditTest extends TestCase
{
    public function testStaleTwoFactorPendingFlagIsClearedWhenForceIsOff(): void
    {
        $user = new User(new Email('jane@example.com'), password_hash('secret123', PASSWORD_BCRYPT, ['cost' => 4]), 'Jane');
        $user->setId(5);
        $user->setRoles(['subscriber']);
        $user->setIsActive(true);
        $user->setEmailVerifiedAt(new \DateTimeImmutable());

        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn($user);

        $settings = $this->createStub(SettingsRepositoryInterface::class);
        $settings->method('get')->willReturnCallback(
            static fn (string $key, ?string $default = null): ?string => $key === 'two_factor_forced_global' ? '0' : $default,
        );

        $session = new class (['lifetime' => 0, 'secure' => false, 'httponly' => true, 'samesite' => 'Lax']) extends SessionManager {
            /** @var array<string, mixed> */
            public array $data = [];

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->data[$key] ?? $default;
            }

            public function set(string $key, mixed $value): void
            {
                $this->data[$key] = $value;
            }

            public function has(string $key): bool
            {
                return isset($this->data[$key]);
            }

            public function remove(string $key): void
            {
                unset($this->data[$key]);
            }

            public function regenerate(): void
            {
            }
        };
        $session->data['two_factor_pending'] = true;

        $useCase = new LoginUseCase(
            $users,
            new PasswordHasher(PASSWORD_BCRYPT, 4),
            $session,
            $this->createStub(RoleRepositoryInterface::class),
            new RateLimiter(sys_get_temp_dir() . '/vl_login_audit_' . uniqid()),
            $settings,
            ['enabled' => false, 'lifetime' => 0],
        );

        $useCase->execute('jane@example.com', 'secret123');

        self::assertArrayNotHasKey('two_factor_pending', $session->data);
    }
}
