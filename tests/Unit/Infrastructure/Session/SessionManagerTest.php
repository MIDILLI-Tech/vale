<?php

declare(strict_types=1);

namespace ValeApp\Tests\Unit\Infrastructure\Session;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ValeApp\Infrastructure\Session\SessionManager;

final class SessionManagerTest extends TestCase
{
    private const CONFIG = ['lifetime' => 120, 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'];

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUnknownSessionIdsAreReplaced(): void
    {
        session_id('attackerchosenidentifier00');
        $session = new SessionManager(self::CONFIG);
        $session->start();

        self::assertNotSame('attackerchosenidentifier00', $session->getId());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testIdleSessionLosesItsLogin(): void
    {
        $session = new SessionManager(self::CONFIG);
        $session->set('user_id', 7);
        $session->set('_last_activity', time() - 121 * 60);
        session_write_close();

        $next = new SessionManager(self::CONFIG);
        self::assertFalse($next->has('user_id'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRememberedSessionSurvivesTheShortLifetime(): void
    {
        $session = new SessionManager(self::CONFIG);
        $session->set('user_id', 7);
        $session->set('_remember_me', true);
        $session->set('_last_activity', time() - 121 * 60);
        session_write_close();

        $next = new SessionManager(self::CONFIG);
        self::assertSame(7, $next->get('user_id'));
    }
}
