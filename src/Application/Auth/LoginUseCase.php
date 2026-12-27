<?php

declare(strict_types=1);

namespace ValeApp\Application\Auth;

use ValeApp\Domain\Roles\Repository\RoleRepositoryInterface;
use ValeApp\Domain\Shared\Exception\ValidationException;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Email;
use ValeApp\Domain\User\Entity\User;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;
use ValeApp\Infrastructure\Security\RateLimiter;
use ValeApp\Infrastructure\Session\SessionManager;

/**
 * Use case: Authenticate a user with email + password.
 */
final class LoginUseCase
{
    /** Failed passwords per account and client before further guesses are refused. */
    private const MAX_FAILURES   = 10;
    private const FAILURE_WINDOW = 900;

    /**
     * Failures of one account from all addresses together. Above it every client
     * gets fewer guesses; locking the account would let anybody lock out its owner.
     */
    private const MAX_ACCOUNT_FAILURES   = 50;
    private const MAX_FAILURES_IN_ATTACK = 2;

    /** @var array{enabled: bool, lifetime: int} */
    private readonly array $rememberConfig;

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly PasswordHasher $hasher,
        private readonly SessionManager $session,
        private readonly RoleRepositoryInterface $roleRepo,
        private readonly RateLimiter $limiter,
        private readonly SettingsRepositoryInterface $settings,
        array $rememberConfig = [],
    ) {
        $this->rememberConfig = array_merge(
            ['enabled' => true, 'lifetime' => 43200],
            $rememberConfig,
        );
    }

    /**
     * @return array{id: int, name: string, email: string, role: string, two_factor_required: bool, two_factor_setup_required: bool}
     * @throws ValidationException on invalid credentials
     */
    public function execute(string $email, string $password, bool $remember = false, string $clientIp = '127.0.0.1'): array
    {
        $emailVo    = new Email($email);
        $failureKey = $clientIp . '|' . $emailVo;

        // The per-IP limit is cleared by any successful login, so a valid account
        // could be used to keep guessing another one. This counter is per target.
        $underAttack = $this->limiter->blocked('login_fail_account', (string) $emailVo, self::MAX_ACCOUNT_FAILURES, self::FAILURE_WINDOW);
        $maxFailures = $underAttack ? self::MAX_FAILURES_IN_ATTACK : self::MAX_FAILURES;
        if ($this->limiter->blocked('login_fail', $failureKey, $maxFailures, self::FAILURE_WINDOW)) {
            throw ValidationException::withMessages(['email' => __('Too many attempts. Please try again later.')]);
        }

        $user = $this->users->findByEmail($emailVo);

        // Spend the same time on unknown addresses, otherwise the response time
        // tells an attacker which emails have an account.
        $passwordOk = $this->hasher->verify($password, $user?->getPassword() ?? $this->hasher->dummyHash());

        if ($user === null || !$passwordOk) {
            $this->limiter->record('login_fail', $failureKey, self::FAILURE_WINDOW);
            $this->limiter->record('login_fail_account', (string) $emailVo, self::FAILURE_WINDOW);
            throw ValidationException::withMessages(['email' => 'Invalid email or password.']);
        }

        $this->limiter->clear('login_fail', $failureKey);

        // New registrations stay inactive until the address is confirmed. That is
        // not a suspension, and the caller can offer a fresh link.
        if (!$user->isActive() && $user->getEmailVerifiedAt() === null && $user->getVerificationToken() !== null) {
            throw ValidationException::withMessages([
                'unverified' => 'Please verify your email address before logging in. Check your inbox for the verification link.',
            ]);
        }

        // Gate deactivated accounts before any branch — a suspended user must
        // not reach the 2FA challenge path either.
        if (!$user->isActive()) {
            throw ValidationException::withMessages(['email' => 'Your account has been deactivated.']);
        }

        if ($user->isTwoFactorEnabled()) {
            return [
                'id'                        => $user->getId(),
                'name'                      => $user->getName(),
                'email'                     => (string) $user->getEmail(),
                'role'                      => User::resolvePrimaryRole($user->getRoles()),
                'two_factor_required'       => true,
                'two_factor_setup_required' => false,
            ];
        }

        // Rehash if needed (algo/cost upgrade)
        if ($this->hasher->needsRehash($user->getPassword())) {
            $user->setPassword($this->hasher->hash($password));
            $this->users->save($user);
        }

        // Record login timestamp
        $user->recordLogin();
        $this->users->updateLastLogin($user->getId());

        // Build session
        $this->session->remove('two_factor_pending');
        $this->session->regenerate();

        if ($remember && $this->rememberConfig['enabled']) {
            $this->session->set('_remember_me', true);
            $this->session->set('_remember_lifetime', $this->rememberConfig['lifetime']);
        }

        $this->limiter->clear('login', $clientIp);

        $primaryRole = User::resolvePrimaryRole($user->getRoles());

        $permissions = $this->roleRepo->findPermissionSlugsForUser($user->getId());

        $this->session->set('user_id', $user->getId());
        $this->session->set('user_name', $user->getName());
        $this->session->set('user_email', (string) $user->getEmail());
        $this->session->set('user_role', $primaryRole);
        $this->session->set('user_roles', $user->getRoles());
        $this->session->set('user_locale', $user->getLocale());
        $this->session->set('user_permissions', $permissions);
        $this->session->set('session_version', $user->getSessionVersion());

        // Force 2FA enrollment when requested globally.
        // If global force is OFF, users are not restricted to the setup page
        // even if a secret has been provisioned for them.
        $twoFactorForced        = $this->settings->get('two_factor_forced_global', '0') === '1';
        $twoFactorSetupRequired = $twoFactorForced && !$user->isTwoFactorEnabled();

        if ($twoFactorSetupRequired) {
            $this->session->set('two_factor_pending', true);
        }

        return [
            'id'                        => $user->getId(),
            'name'                      => $user->getName(),
            'email'                     => (string) $user->getEmail(),
            'role'                      => $primaryRole,
            'two_factor_required'       => false,
            'two_factor_setup_required' => $twoFactorSetupRequired,
        ];
    }
}
