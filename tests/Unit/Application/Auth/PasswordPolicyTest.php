<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Application\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ValeApp\Application\Auth\PasswordPolicy;

final class PasswordPolicyTest extends TestCase
{
    public function testAcceptsPasswordThatMeetsEveryRule(): void
    {
        self::assertNull(PasswordPolicy::violation('Str0ng!pass'));
    }

    #[DataProvider('refusedPasswords')]
    public function testRefusesWeakOrUnhashablePasswords(string $password): void
    {
        self::assertNotNull(PasswordPolicy::violation($password));
    }

    /** @return array<string, array{string}> */
    public static function refusedPasswords(): array
    {
        return [
            'too short'                => ['Aa1!'],
            'no special character'     => ['Passw0rdPassw0rd'],
            'no digit'                 => ['Password!'],
            'truncated by bcrypt'      => ['Aa1!' . str_repeat('x', 69)],
            'NUL byte breaks the hash' => ["Str0ng!\0pass"],
        ];
    }
}
