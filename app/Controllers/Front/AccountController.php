<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Front;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Views\Twig;
use ValeApp\Application\Auth\PasswordPolicy;
use ValeApp\Application\Auth\TwoFactorService;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Application\Seo\SeoState;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\ValueObject\Email;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\User\Entity\User;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;
use ValeApp\Infrastructure\Cache\PageCache;
use ValeApp\Infrastructure\Media\AvatarStorage;
use ValeApp\Infrastructure\Payment\PayPalGateway;
use ValeApp\Infrastructure\Payment\StripeGateway;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Security\Encrypter;
use ValeApp\Infrastructure\Security\RateLimiter;
use ValeApp\Infrastructure\Session\SessionManager;

final class AccountController
{
    public function __construct(
        private readonly Twig $twig,
        private readonly SessionManager $session,
        private readonly DbalSettingsRepository $settings,
        private readonly UserRepositoryInterface $users,
        private readonly PasswordHasher $hasher,
        private readonly Connection $db,
        private readonly SubscriptionService $subscriptionService,
        private readonly PlanRepositoryInterface $plans,
        private readonly TwoFactorService $twoFactorService,
        private readonly SeoState $seoState,
        private readonly AvatarStorage $avatars,
        private readonly PageCache $pageCache,
        private readonly RateLimiter $rateLimiter,
        private readonly ?OrderRepositoryInterface $orders = null,
        private readonly ?OrderLogRepositoryInterface $orderLogs = null,
        private readonly ?MailService $mailer = null,
        private readonly ?SubscriberRepositoryInterface $subscribers = null,
        private readonly ?StripeGateway $stripe = null,
        private readonly ?PayPalGateway $paypal = null,
        private readonly ?Encrypter $encrypter = null,
    ) {
    }

    /**
     * A hijacked session must not be able to guess the password or the second
     * factor through the account forms, which have no login rate limit.
     */
    private function credentialGuessesExhausted(int $userId): bool
    {
        return $this->rateLimiter->blocked('account_credential', 'user-' . $userId, 10, 900);
    }

    private function passwordMatches(User $user, string $password): bool
    {
        if ($this->hasher->verify($password, $user->getPassword())) {
            return true;
        }

        $this->rateLimiter->record('account_credential', 'user-' . $user->getId(), 900);

        return false;
    }

    /** @param array<string, mixed> $input */
    private function stringInput(array $input, string $key, string $default = ''): string
    {
        $value = $input[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }

    private function accountPrefix(): string
    {
        return '/' . (trim((string) $this->settings->get('routing_account_prefix', '/account'), '/') ?: 'account');
    }

    private function loginUrl(): string
    {
        $prefix = trim((string) $this->settings->get('routing_login_prefix', '/login'));

        return site_url('/' . ltrim($prefix !== '' ? $prefix : '/login', '/'));
    }

    private function verifyEmailUrl(string $token, string $locale): string
    {
        $prefix = trim((string) $this->settings->get('routing_verify_email_prefix', '/verify-email'));

        return absolute_url('/' . ltrim($prefix !== '' ? $prefix : '/verify-email', '/'), [], [
            'lang'  => $locale,
            'token' => $token,
        ]);
    }

    public function index(Request $request, Response $response): Response
    {
        return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
    }

    public function profile(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');
        $user   = $this->users->findById($userId);

        if ($user === null) {
            $this->session->flash('error', __('User not found.'));
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        if ($request->getMethod() === 'POST') {
            return $this->updateProfile($request, $response, $user);
        }

        $data = [
            'user' => $user,
        ];

        if ($this->session->has('two_factor_new_codes')) {
            $data['two_factor_new_codes'] = $this->session->get('two_factor_new_codes');
            $this->session->remove('two_factor_new_codes');
        }

        return $this->twig->render($response, 'account/profile.twig', $data);
    }

    /**
     * Applies the public profile bio and display name to the user object.
     * Persistence happens only after the whole form validates.
     */
    private function applyPublicProfile(Request $request, \ValeApp\Domain\User\Entity\User $user): bool
    {
        $body    = (array) $request->getParsedBody();
        $changed = false;

        if (array_key_exists('bio', $body)) {
            $bio = mb_substr(trim(strip_tags((string) $body['bio'])), 0, 2000);
            $bio = $bio === '' ? null : $bio;
            if ($bio !== $user->getBio()) {
                $user->setBio($bio);
                $changed = true;
            }
        }

        if (array_key_exists('display_name', $body)) {
            $displayName = mb_substr(trim(strip_tags((string) $body['display_name'])), 0, 255);
            $displayName = $displayName === '' ? null : $displayName;
            if ($displayName !== $user->getDisplayName()) {
                $user->setDisplayName($displayName);
                $changed = true;
            }
        }

        return $changed;
    }

    public function uploadAvatar(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');
        $user   = $this->users->findById($userId);

        if ($user === null) {
            $this->session->flash('error', __('User not found.'));
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        $maxKb  = AvatarStorage::maxKilobytes((int) $this->settings->get('avatar_max_kb', '1024'));
        $limit  = max(0, min(1000, (int) $this->settings->get('avatar_upload_limit', '1')));

        if ($limit > 0 && !$this->rateLimiter->attempt('avatar-upload', 'user-' . $userId, $limit, 3600)) {
            $this->session->flash('error', __('Too many uploads. Please try again later.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $file = $request->getUploadedFiles()['avatar'] ?? null;

        try {
            if (!$file instanceof UploadedFileInterface) {
                throw new \RuntimeException(__('Please choose an image to upload.'));
            }

            $path = $this->avatars->store($file, $maxKb * 1024);
        } catch (\Throwable $e) {
            $this->session->flash('error', e($e->getMessage()));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $previous = $user->getAvatar();
        $user->setAvatar($path);
        $this->users->save($user);
        $this->avatars->delete($previous);
        // Cached pages embed the previous avatar URL, whose file no longer exists.
        $this->pageCache->flush();

        $this->session->flash('success', __('Profile picture updated.'));
        return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
    }

    public function deleteAvatar(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');
        $user   = $this->users->findById($userId);

        if ($user === null) {
            $this->session->flash('error', __('User not found.'));
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        $this->avatars->delete($user->getAvatar());
        $user->setAvatar(null);
        $this->users->save($user);
        $this->pageCache->flush();

        $this->session->flash('success', __('Profile picture removed.'));
        return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
    }

    public function resendVerification(Request $request, Response $response): Response
    {
        if ($request->getMethod() !== 'POST') {
            return $response->withHeader('Allow', 'POST')->withStatus(405);
        }

        $userId = (int) $this->session->get('user_id');
        $user   = $this->users->findById($userId);

        if ($user === null) {
            $this->session->flash('error', __('User not found.'));
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        if ($user->getEmailVerifiedAt() !== null) {
            $this->session->flash('success', __('Your email is already verified.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        if (!$this->rateLimiter->attempt('verify-resend', 'user-' . $userId, 3, 3600)) {
            $this->session->flash('error', __('Too many attempts. Please try again later.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $user->setVerificationToken(bin2hex(random_bytes(32)));
        $user->setVerificationTokenExpiresAt(new \DateTimeImmutable('+24 hours'));
        $this->users->save($user);

        if ($this->mailer !== null) {
            try {
                $verifyUrl = $this->verifyEmailUrl((string) $user->getVerificationToken(), $user->getLocale());
                $this->mailer->sendTemplate(
                    (string) $user->getEmail(),
                    'Verify your email address',
                    'mail/email-verify',
                    [
                        'name'       => $user->getName(),
                        'verify_url' => $verifyUrl,
                    ],
                    locale: $user->getLocale(),
                    recipientType: 'customer',
                );
            } catch (\Throwable) {
                // silent
            }
        }

        $this->session->flash('success', __('Verification email sent. Please check your inbox.'));
        return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
    }

    public function setupTwoFactor(Request $request, Response $response): Response
    {
        return $response->withHeader('Location', site_url($this->accountPrefix() . '/two-factor/setup'))->withStatus(302);
    }

    public function enableTwoFactor(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');
        $user   = $this->users->findById($userId);

        if ($user === null) {
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        $body   = (array) $request->getParsedBody();
        // Never take the secret from the form: only the one shown on the setup
        // page of this session is known to belong to this account.
        $secret = (string) $this->session->get(self::TWO_FACTOR_SETUP_SESSION_KEY, '');
        $code   = trim($this->stringInput($body, 'code'));

        if ($user->isTwoFactorEnabled()) {
            $this->session->flash('info', __('Two-factor authentication is already enabled.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $currentPassword = $this->stringInput($body, 'current_password');
        if ($currentPassword === '') {
            $this->session->flash('error', __('Current password is required to enable two-factor authentication.'));
            return $response->withHeader('Location', site_url($this->accountPrefix() . '/two-factor/setup'))->withStatus(302);
        }
        if ($this->credentialGuessesExhausted($userId)) {
            $this->session->flash('error', __('Too many attempts. Please try again later.'));
            return $response->withHeader('Location', site_url($this->accountPrefix() . '/two-factor/setup'))->withStatus(302);
        }
        if (!$this->passwordMatches($user, $currentPassword)) {
            $this->session->flash('error', __('Current password is incorrect.'));
            return $response->withHeader('Location', site_url($this->accountPrefix() . '/two-factor/setup'))->withStatus(302);
        }

        $slice = $secret !== '' ? $this->twoFactorService->verifyCodeSlice($secret, $code) : null;
        if ($slice !== null) {
            $this->session->remove(self::TWO_FACTOR_SETUP_SESSION_KEY);
            $codes = $this->twoFactorService->generateRecoveryCodes();
            $user->setTwoFactorSecret($secret);
            $user->setTwoFactorEnabled(true);
            $user->setTwoFactorRecoveryCodes($codes);
            $user->setTotpLastSlice($slice);
            $user->incrementSessionVersion();
            $this->users->save($user);

            $this->session->set('session_version', $user->getSessionVersion());
            $this->session->set('two_factor_new_codes', $codes);

            // Release the forced-setup gate now that 2FA is enrolled.
            if ($this->session->has('two_factor_pending')) {
                $this->session->remove('two_factor_pending');
            }

            $this->session->flash('success', __('Two-factor authentication has been enabled.'));
            return $this->twig->render($response, 'account/two-factor-confirmed.twig', [
                'user'                 => $user,
                'two_factor_new_codes' => $codes,
            ]);
        } else {
            $this->session->flash('error', __('Invalid authentication code. Please try again.'));
            return $response->withHeader('Location', site_url($this->accountPrefix() . '/two-factor/setup'))->withStatus(302);
        }
    }

    public function disableTwoFactor(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');
        $user   = $this->users->findById($userId);

        if ($user === null) {
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        if ($this->settings->get('two_factor_forced_global', '0') === '1') {
            $this->session->flash('error', __('Two-factor authentication cannot be disabled because it is required by the administrator.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $body            = (array) $request->getParsedBody();
        $code            = trim($this->stringInput($body, 'code'));
        $recoveryCode    = trim($this->stringInput($body, 'recovery_code'));
        $currentPassword = $this->stringInput($body, 'current_password');

        if ($currentPassword === '') {
            $this->session->flash('error', __('Current password is required to disable two-factor authentication.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        if ($this->credentialGuessesExhausted($userId)) {
            $this->session->flash('error', __('Too many attempts. Please try again later.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        if (!$this->passwordMatches($user, $currentPassword)) {
            $this->session->flash('error', __('Current password is incorrect.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $verified = false;

        if ($code !== '') {
            // A code that was already used to log in must not disable 2FA as well.
            $slice    = $this->twoFactorService->verifyCodeSlice((string) $user->getTwoFactorSecret(), $code);
            $verified = $slice !== null && $slice > ($user->getTotpLastSlice() ?? 0);
        } elseif ($recoveryCode !== '') {
            $recoveryCodes = $user->getTwoFactorRecoveryCodes();
            foreach ($recoveryCodes as $candidate) {
                if (is_string($candidate) && $candidate !== '' && hash_equals($candidate, $recoveryCode)) {
                    $verified = true;
                    break;
                }
            }
            if ($verified) {
                $user->setTwoFactorRecoveryCodes(array_values(array_diff($recoveryCodes, [$recoveryCode])));
            }
        }

        if (!$verified) {
            $this->rateLimiter->record('account_credential', 'user-' . $userId, 900);
            $this->session->flash('error', __('Invalid code. 2FA could not be disabled.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $user->setTwoFactorEnabled(false);
        $user->setTwoFactorSecret(null);
        $user->setTwoFactorRecoveryCodes([]);
        $user->incrementSessionVersion();
        $this->users->save($user);

        $this->session->set('session_version', $user->getSessionVersion());
        $this->session->flash('success', __('Two-factor authentication has been disabled.'));

        return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
    }

    public function showTwoFactorSetup(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');
        $user   = $this->users->findById($userId);

        if ($user === null) {
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        if ($user->isTwoFactorEnabled()) {
            $this->session->remove('two_factor_pending');
            return $response->withHeader('Location', site_url($this->accountPrefix() . '/profile'))->withStatus(302);
        }

        // Stable while this session sets it up, but never shared with another one:
        // a secret stored with the account could have been read by somebody who
        // was logged in earlier, and would stay valid after the owner enables it.
        $secret = (string) $this->session->get(self::TWO_FACTOR_SETUP_SESSION_KEY, '');
        if ($secret === '') {
            $secret = $this->twoFactorService->generateSecret();
            $this->session->set(self::TWO_FACTOR_SETUP_SESSION_KEY, $secret);
        }

        $data = [
            'user'                => $user,
            'two_factor_force'    => $this->session->has('two_factor_pending') || $this->settings->get('two_factor_forced_global', '0') === '1',
            'two_factor_secret'   => $secret,
            'two_factor_qr_code'  => $this->twoFactorService->generateQrCodeBase64(
                $this->twoFactorService->getQrCodeUri(
                    $secret,
                    (string) $user->getEmail(),
                    $this->settings->get('site_name', 'Vale')
                )
            ),
        ];

        // Ensure language switcher can handle the forced-setup page correctly
        $locales        = explode(',', $this->settings->get('content_languages', 'en'));
        $translationMap = [];
        $accountPrefix  = $this->accountPrefix();
        foreach ($locales as $l) {
            $l                  = trim($l);
            $translationMap[$l] = $accountPrefix . '/two-factor/forced-setup';
        }
        $this->seoState->setTranslations($translationMap);

        return $this->twig->render($response, 'account/two-factor-setup.twig', $data);
    }

    public function regenerateRecoveryCodes(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');
        $user   = $this->users->findById($userId);

        if ($user === null || !$user->isTwoFactorEnabled()) {
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $body            = (array) $request->getParsedBody();
        $currentPassword = $this->stringInput($body, 'current_password');
        if ($currentPassword === '') {
            $this->session->flash('error', __('Current password is required to regenerate recovery codes.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }
        if ($this->credentialGuessesExhausted($userId)) {
            $this->session->flash('error', __('Too many attempts. Please try again later.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }
        if (!$this->passwordMatches($user, $currentPassword)) {
            $this->session->flash('error', __('Current password is incorrect.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $codes = $this->twoFactorService->generateRecoveryCodes();
        $user->setTwoFactorRecoveryCodes($codes);
        $this->users->save($user);

        $this->session->set('two_factor_new_codes', $codes);
        $this->session->flash('success', __('Recovery codes have been regenerated.'));

        return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
    }

    private function updateProfile(Request $request, Response $response, User $user): Response
    {
        $body                 = (array) $request->getParsedBody();
        $publicProfileChanged = $this->applyPublicProfile($request, $user);
        $name                 = trim($this->stringInput($body, 'name'));
        $email                = mb_strtolower(trim($this->stringInput($body, 'email', (string) $user->getEmail())));
        $currentPassword      = $this->stringInput($body, 'current_password');
        $newPassword          = $this->stringInput($body, 'new_password');
        $locale               = trim($this->stringInput($body, 'locale', $user->getLocale()));
        if (preg_match('/^[a-z]{2,3}([_-][a-z0-9]{2,8})*$/iD', $locale) !== 1) {
            $locale = $user->getLocale();
        }

        $errors = [];

        if ($name === '') {
            $errors[] = 'Name is required.';
        }

        if ($email === '') {
            $errors[] = 'Email is required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Invalid email address.';
        }

        if ($currentPassword !== '' && $this->credentialGuessesExhausted((int) $user->getId())) {
            $errors[] = __('Too many attempts. Please try again later.');
        } elseif ($newPassword !== '') {
            $violation = PasswordPolicy::violation($newPassword);
            if ($currentPassword === '') {
                $errors[] = 'Current password is required to set a new password.';
            } elseif (!$this->passwordMatches($user, $currentPassword)) {
                $errors[] = 'Current password is incorrect.';
            } elseif ($violation !== null) {
                $errors[] = $violation;
            }
        }

        if (!empty($errors)) {
            return $this->twig->render($response->withStatus(422), 'account/profile.twig', [
                'user'   => $user,
                'errors' => $errors,
            ]);
        }

        $user->setName($name);
        $user->setLocale($locale);

        $emailChanged = false;
        if ($email !== (string) $user->getEmail()) {
            if ($this->settings->get('enable_email_change', '1') !== '1') {
                $this->session->flash('error', __('Email change is not allowed by the administrator.'));
                return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
            }

            $emailVo = new Email($email);

            $existing = $this->users->findByEmail($emailVo);
            if ($existing !== null && $existing->getId() !== $user->getId()) {
                $this->session->flash('error', __('This email is already in use.'));
                return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
            }

            // Moving the account address is a credential-level action: a borrowed
            // session must not be able to point it at an attacker inbox silently.
            if ($currentPassword === '' || !$this->passwordMatches($user, $currentPassword)) {
                return $this->twig->render($response->withStatus(422), 'account/profile.twig', [
                    'user'   => $user,
                    'errors' => [$currentPassword === ''
                        ? 'Current password is required to change your email address.'
                        : 'Current password is incorrect.'],
                ]);
            }

            $previousEmail = (string) $user->getEmail();
            $user->setEmail($emailVo);
            // Also with the verification at sign-up switched off: a typed address
            // proves nothing, and data stored under it may belong to somebody else.
            $user->setEmailVerifiedAt(null);
            $user->setVerificationToken(bin2hex(random_bytes(32)));
            $user->setVerificationTokenExpiresAt(new \DateTimeImmutable('+24 hours'));
            $emailChanged = true;
            // Reset links already sent to the previous address must die with it.
            $this->db->delete(VL_DB_PREFIX . 'password_resets', ['user_id' => $user->getId()]);

            // Tell the previous address, so a silent takeover is visible to its owner.
            if ($this->mailer !== null) {
                try {
                    $this->mailer->sendTemplate(
                        $previousEmail,
                        __('Your email address was changed'),
                        'mail/email-changed',
                        [
                            'name'           => $user->getName(),
                            'previous_email' => $previousEmail,
                            'new_email'      => (string) $user->getEmail(),
                        ],
                        locale: $user->getLocale(),
                        recipientType: 'customer',
                    );
                } catch (\Throwable) {
                    // silent
                }
            }

            if ($this->mailer !== null) {
                try {
                    $verifyUrl = $this->verifyEmailUrl((string) $user->getVerificationToken(), $user->getLocale());
                    $this->mailer->sendTemplate(
                        (string) $user->getEmail(),
                        'Verify your email address',
                        'mail/email-verify',
                        [
                            'name'       => $user->getName(),
                            'verify_url' => $verifyUrl,
                        ],
                        locale: $user->getLocale(),
                        recipientType: 'customer',
                    );
                } catch (\Throwable) {
                    // silent
                }
            }
        }

        if ($newPassword !== '') {
            $user->setPassword($this->hasher->hash($newPassword));
        }

        $this->users->save($user);

        if ($publicProfileChanged) {
            $this->pageCache->flush();
        }

        if ($newPassword !== '') {
            $this->db->executeStatement(
                'UPDATE ' . VL_DB_PREFIX . 'users SET session_version = session_version + 1 WHERE id = ?',
                [$user->getId()],
            );
            $newVersion = $this->db->fetchOne(
                'SELECT session_version FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
                [$user->getId()],
            );
            if ($newVersion !== false) {
                $this->session->set('session_version', (int) $newVersion);
            }
        }

        $this->session->set('user_name', $user->getName());
        $this->session->set('user_email', (string) $user->getEmail());
        $this->session->set('user_locale', $user->getLocale());

        $this->session->flash('success', $emailChanged
            ? __('Profile updated. Please check your email to verify your new address.')
            : __('Profile updated successfully.'));
        return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
    }

    public function addresses(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');
        $row    = $this->db->fetchAssociative(
            'SELECT billing_address, shipping_address FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
            [$userId],
        );

        $billingAddress  = [];
        $shippingAddress = [];
        if ($row !== false) {
            $billingAddress  = $row['billing_address']   !== null ? $this->decryptUserAddressFields(json_decode($row['billing_address'], true)  ?? []) : [];
            $shippingAddress = $row['shipping_address']  !== null ? $this->decryptUserAddressFields(json_decode($row['shipping_address'], true) ?? []) : [];
        }

        if ($request->getMethod() === 'POST') {
            return $this->updateAddresses($request, $response, $userId, $billingAddress, $shippingAddress);
        }

        return $this->twig->render($response, 'account/addresses.twig', [
            'billing'   => $billingAddress,
            'shipping'  => $shippingAddress,
            'countries' => $this->getCountries(),
        ]);
    }

    private function updateAddresses(Request $request, Response $response, int $userId, array $currentBilling, array $currentShipping): Response
    {
        $body = (array) $request->getParsedBody();

        $billing = [
            'first_name' => trim($this->stringInput($body, 'billing_first_name', (string) ($currentBilling['first_name'] ?? ''))),
            'last_name'  => trim($this->stringInput($body, 'billing_last_name', (string) ($currentBilling['last_name'] ?? ''))),
            'company'    => trim($this->stringInput($body, 'billing_company', (string) ($currentBilling['company'] ?? ''))),
            'address_1'  => trim($this->stringInput($body, 'billing_address_1', (string) ($currentBilling['address_1'] ?? ''))),
            'address_2'  => trim($this->stringInput($body, 'billing_address_2', (string) ($currentBilling['address_2'] ?? ''))),
            'city'       => trim($this->stringInput($body, 'billing_city', (string) ($currentBilling['city'] ?? ''))),
            'state'      => trim($this->stringInput($body, 'billing_state', (string) ($currentBilling['state'] ?? ''))),
            'postcode'   => trim($this->stringInput($body, 'billing_postcode', (string) ($currentBilling['postcode'] ?? ''))),
            'country'    => trim($this->stringInput($body, 'billing_country', (string) ($currentBilling['country'] ?? ''))),
            'phone'      => trim($this->stringInput($body, 'billing_phone', (string) ($currentBilling['phone'] ?? ''))),
        ];

        $sameAsBilling = isset($body['same_as_billing']);
        if ($sameAsBilling) {
            $shipping = $billing;
        } else {
            $shipping = [
                'first_name' => trim($this->stringInput($body, 'shipping_first_name', (string) ($currentShipping['first_name'] ?? ''))),
                'last_name'  => trim($this->stringInput($body, 'shipping_last_name', (string) ($currentShipping['last_name'] ?? ''))),
                'company'    => trim($this->stringInput($body, 'shipping_company', (string) ($currentShipping['company'] ?? ''))),
                'address_1'  => trim($this->stringInput($body, 'shipping_address_1', (string) ($currentShipping['address_1'] ?? ''))),
                'address_2'  => trim($this->stringInput($body, 'shipping_address_2', (string) ($currentShipping['address_2'] ?? ''))),
                'city'       => trim($this->stringInput($body, 'shipping_city', (string) ($currentShipping['city'] ?? ''))),
                'state'      => trim($this->stringInput($body, 'shipping_state', (string) ($currentShipping['state'] ?? ''))),
                'postcode'   => trim($this->stringInput($body, 'shipping_postcode', (string) ($currentShipping['postcode'] ?? ''))),
                'country'    => trim($this->stringInput($body, 'shipping_country', (string) ($currentShipping['country'] ?? ''))),
                'phone'      => trim($this->stringInput($body, 'shipping_phone', (string) ($currentShipping['phone'] ?? ''))),
            ];
        }

        $this->db->update(VL_DB_PREFIX . 'users', [
            'billing_address'  => json_encode($this->encryptUserAddressFields($billing)),
            'shipping_address' => json_encode($this->encryptUserAddressFields($shipping)),
            'updated_at'       => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], ['id' => $userId]);

        $this->session->flash('success', __('Addresses updated successfully.'));
        return $response->withHeader('Location', $this->accountPrefix() . '/addresses')->withStatus(302);
    }

    public function orders(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');

        $allOrders = [];
        if ($this->orders !== null) {
            $allOrders = $this->orders->findByUserId($userId, client_side_search_fetch_limit(), 0);
        }

        $ordersJson = [];
        foreach ($allOrders as $o) {
            if ($o->getOrderType() === 'subscription') {
                $itemsLabel = $o->getPlanName() ?: 'Membership';
            } else {
                $names      = array_map(fn ($i) => $i['name'] ?? '', $o->getItems());
                $all        = implode(', ', $names);
                $itemsLabel = mb_strlen($all) > 40 ? mb_substr($all, 0, 40) . '...' : $all;
            }
            $isTrialStart = str_starts_with((string) $o->getTransactionId(), 'trial:');

            $ordersJson[] = [
                'orderNumber' => $o->getOrderNumber(),
                'createdAt'   => $o->getCreatedAt()->format('Y-m-d'),
                'orderType'   => $o->getOrderType(),
                'itemsLabel'  => $itemsLabel,
                'total'       => number_format((float) $o->getTotal(), 2, '.', ''),
                'status'      => $o->getStatus(),
                'statusLabel' => $isTrialStart ? __('Trial started') : __((string) $o->getStatus()),
            ];
        }

        return $this->twig->render($response, 'account/orders.twig', [
            'orders'     => $allOrders,
            'ordersJson' => json_encode($ordersJson, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ]);
    }

    public function subscription(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');

        $activeSubscription = null;
        $sub                = $this->subscriptionService->findActiveByUserId($userId);
        if ($sub !== null) {
            $plan               = $this->plans->findById((int) $sub['plan_id']);
            $sub['plan']        = $plan;
            $activeSubscription = $sub;
        }

        return $this->twig->render($response, 'account/subscription.twig', [
            'active_subscription'  => $activeSubscription,
            'change_plans'         => $this->subscriptionService->changePlanOptions($activeSubscription),
            'change_plan_later'    => ($activeSubscription['gateway'] ?? '') === 'paypal',
            'pending_plan'         => $this->subscriptionService->findPendingPlanByUserId((int) $userId),
            'pending_effective_at' => $activeSubscription['pending_plan_effective_at'] ?? null,
        ]);
    }

    public function cancelSubscription(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');

        if ($request->getMethod() !== 'POST') {
            $this->session->flash('info', __('Subscription checkout cancelled.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/subscription')->withStatus(302);
        }

        if ($userId === 0) {
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        $sub = $this->subscriptionService->findActiveByUserId($userId);
        if ($sub === null) {
            $this->session->flash('error', __('No active subscription found.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/subscription')->withStatus(302);
        }

        $user = $this->fetchUser($userId);

        try {
            $gateway      = $sub['gateway']                 ?? '';
            $gatewaySubId = (string) ($sub['gateway_subscription_id'] ?? '');
            $isLifetime   = str_starts_with($gatewaySubId, 'LIFETIME-');

            if ($gatewaySubId !== '') {
                if (!$this->subscriptionService->cancelByGatewayId($gatewaySubId, true)) {
                    throw new \RuntimeException(__('Subscription could not be found.'));
                }
            } else {
                $this->subscriptionService->cancelSubscription($gatewaySubId);
            }

            $orderRow = $this->db->fetchAssociative(
                'SELECT id FROM ' . VL_DB_PREFIX . 'orders' . ' WHERE subscription_id = ? AND order_type = ? ORDER BY id DESC LIMIT 1',
                [$gatewaySubId, 'subscription'],
            );

            if ($orderRow !== false && $this->orderLogs !== null) {
                $this->orderLogs->add(
                    (int) $orderRow['id'],
                    'subscription_cancelled',
                    __('Cancelled by user.'),
                    'user',
                    $userId,
                    $user['username'] ?? '',
                );
            }

            $planName = trim((string) ($sub['plan_name'] ?? ''));
            if ($planName === '') {
                $plan = $this->plans->findById((int) ($sub['plan_id'] ?? 0));
                if ($plan !== null) {
                    $planName = $plan->getName();
                }
            }
            if ($planName === '') {
                $planName = 'Membership';
            }

            $expiresAt = !empty($sub['expires_at']) ? (new \DateTimeImmutable($sub['expires_at']))->format('Y-m-d') : null;
            $this->sendSubscriptionMail('cancelled', $userId, $planName, $expiresAt);

            // PayPal agreements and lifetime purchases terminate immediately;
            // Stripe cancellations take effect at the end of the period.
            if ($gateway === 'paypal' || $isLifetime) {
                $this->session->flash('success', __('Your subscription has been cancelled.'));
            } else {
                $this->session->flash('success', __('Subscription will be cancelled at the end of the billing period.'));
            }
        } catch (\Throwable $e) {
            $this->session->flash('error', __('Failed to cancel subscription: :message', [':message' => htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')]));
        }

        return $response->withHeader('Location', $this->accountPrefix() . '/subscription')->withStatus(302);
    }

    public function delete(Request $request, Response $response): Response
    {
        $userId = (int) $this->session->get('user_id');

        if ($this->settings->get('gdpr_account_deletion_enabled', '1') !== '1') {
            $this->session->flash('error', __('Account deletion is not enabled.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        if ($request->getMethod() === 'POST') {
            return $this->deleteAccount($request, $response, $userId);
        }

        $user = $this->users->findById($userId);
        if ($user === null) {
            $this->session->flash('error', __('User not found.'));
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        $canDelete = $this->canDeleteOwnAccount($user);
        if (!$canDelete && $this->settings->get('gdpr_download_enabled', '0') !== '1') {
            $this->session->flash('error', __('You cannot delete your own account.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        return $this->twig->render($response, 'account/delete.twig', [
            'can_delete_account' => $canDelete,
        ]);
    }

    public function downloadData(Request $request, Response $response): Response
    {
        if ($this->settings->get('gdpr_download_enabled', '0') !== '1') {
            $this->session->flash('error', __('Data download is not enabled.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/delete')->withStatus(302);
        }

        $userId = (int) $this->session->get('user_id');
        $user   = $this->users->findById($userId);

        if ($user === null) {
            return $response->withStatus(404);
        }

        $data = $this->gatherUserData($user);

        $filename = 'personal-data-' . date('Y-m-d') . '.json';
        $payload  = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        $response->getBody()->write($payload);
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withStatus(200);
    }

    private function gatherUserData(User $user): array
    {
        $userId = $user->getId();
        $email  = (string) $user->getEmail();
        // Records found by address only: an unconfirmed address may be typed in
        // by anybody, so those records are left out until it is confirmed.
        $ownEmail = $user->getEmailVerifiedAt() !== null ? $email : null;

        $data = [
            'profile' => [
                'name'          => $user->getName(),
                'display_name'  => $user->getDisplayName(),
                'bio'           => $user->getBio(),
                'avatar'        => $user->getAvatar(),
                'email'         => $email,
                'locale'        => $user->getLocale(),
                'sso_provider'  => $user->getSsoProvider(),
                'last_login_at' => $user->getLastLoginAt()?->format('Y-m-d H:i:s'),
                'created_at'    => $user->getCreatedAt()?->format('Y-m-d H:i:s'),
            ],
            'addresses'    => [],
            'orders'       => [],
            'subscription' => null,
            'comments'     => [],
            'forms'        => [],
            'consents'     => [],
            'withdrawals'  => [],
            'newsletter'   => null,
            'exported_at'  => date('Y-m-d H:i:s'),
        ];

        // Addresses
        $row = $this->db->fetchAssociative(
            'SELECT billing_address, shipping_address FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
            [$userId],
        );
        if ($row) {
            $data['addresses'] = [
                'billing'  => $this->decryptUserAddressFields(json_decode((string) $row['billing_address'], true) ?? []),
                'shipping' => $this->decryptUserAddressFields(json_decode((string) $row['shipping_address'], true) ?? []),
            ];
        }

        // Orders (paginated so no order is silently left out of the export)
        if ($this->orders) {
            $offset = 0;
            do {
                $orders = $this->orders->findByUserId($userId, 500, $offset);
                foreach ($orders as $order) {
                    $data['orders'][] = [
                        'order_number'     => $order->getOrderNumber(),
                        'status'           => $order->getStatus(),
                        'total'            => $order->getTotal(),
                        'currency'         => $order->getCurrency(),
                        'created_at'       => $order->getCreatedAt()->format('Y-m-d H:i:s'),
                        'items'            => $order->getItems(),
                        'payment_method'   => $order->getPaymentMethod(),
                        'billing'          => $order->getBilling(),
                        'shipping_address' => $order->getShippingAddress(),
                        'customer_note'    => $order->getCustomerNote(),
                        'tracking_number'  => $order->getTrackingNumber(),
                        'carrier'          => $order->getCarrier(),
                    ];
                }
                $offset += 500;
            } while (count($orders) === 500);
        }

        // Subscription
        $sub = $this->subscriptionService->findActiveByUserId($userId);
        if ($sub) {
            $data['subscription'] = [
                'plan_name'  => $sub['plan_name']  ?? '',
                'status'     => $sub['status']     ?? '',
                'expires_at' => $sub['expires_at'] ?? '',
                'gateway'    => $sub['gateway']    ?? '',
            ];
        }

        // Comments
        $commentRows = $this->db->fetchAllAssociative(
            'SELECT body, entity_type, entity_id, status, created_at FROM ' . VL_DB_PREFIX . 'comments WHERE user_id = ? OR LOWER(author_email) = LOWER(?)',
            [$userId, $ownEmail]
        );
        foreach ($commentRows as $cr) {
            $data['comments'][] = $cr;
        }

        // Form submissions (the email field or the stored answers may hold it)
        $formRows = $ownEmail === null ? [] : $this->db->fetchAllAssociative(
            'SELECT fs.id, fs.form_id, f.name AS form_name, fs.data, fs.submitter_email, fs.created_at'
            . ' FROM ' . VL_DB_PREFIX . 'form_submissions fs'
            . ' LEFT JOIN ' . VL_DB_PREFIX . 'forms f ON f.id = fs.form_id'
            . ' WHERE LOWER(fs.submitter_email) = LOWER(?) OR LOWER(fs.data) LIKE LOWER(?)'
            . ' ORDER BY fs.id DESC',
            [$ownEmail, '%' . $ownEmail . '%'],
        );
        foreach ($formRows as $formRow) {
            $decoded = json_decode((string) ($formRow['data'] ?? ''), true);
            // LIKE also finds "joann@…" for "ann@…" and treats "_" as a wildcard.
            // Another person's submission must not end up in this export.
            if (!$this->submissionBelongsTo($email, (string) ($formRow['submitter_email'] ?? ''), $decoded)) {
                continue;
            }
            if (is_array($decoded)) {
                $formRow['data'] = $decoded;
            }
            $data['forms'][] = $formRow;
        }

        // Consent records (the anonymous consent id itself is not personal data)
        $consentRows = $this->db->fetchAllAssociative(
            'SELECT action, categories, policy_version, created_at'
            . ' FROM ' . VL_DB_PREFIX . 'consent_log WHERE user_id = ? ORDER BY id DESC',
            [$userId],
        );
        foreach ($consentRows as $consentRow) {
            $decoded = json_decode((string) ($consentRow['categories'] ?? ''), true);
            if (is_array($decoded)) {
                $consentRow['categories'] = $decoded;
            }
            $data['consents'][] = $consentRow;
        }

        // Withdrawal requests, matched by email or by the customer's orders
        $withdrawalRows = $this->db->fetchAllAssociative(
            'SELECT id, order_id, order_number, customer_name, customer_email, items, items_note, reason, status,'
            . ' reference, locale, deadline_at, source, ip_address, processed_at, created_at'
            . ' FROM ' . VL_DB_PREFIX . 'withdrawal_requests'
            . ' WHERE LOWER(customer_email) = LOWER(?)'
            . ' OR order_id IN (SELECT id FROM ' . VL_DB_PREFIX . 'orders WHERE user_id = ?)'
            . ' ORDER BY id DESC',
            [$ownEmail, $userId],
        );
        foreach ($withdrawalRows as $withdrawalRow) {
            $decoded = json_decode((string) ($withdrawalRow['items'] ?? ''), true);
            if (is_array($decoded)) {
                $withdrawalRow['items'] = $decoded;
            }
            $data['withdrawals'][] = $withdrawalRow;
        }

        // Newsletter
        if ($this->subscribers) {
            $subscriber = $ownEmail !== null
                ? $this->subscribers->findByEmail($ownEmail)
                : $this->subscribers->findByUserId((int) $userId);
            if ($subscriber) {
                $data['newsletter'] = [
                    'status'     => $subscriber->getStatus(),
                    'tags'       => $subscriber->getTags(),
                    'created_at' => $subscriber->getCreatedAt()?->format('Y-m-d H:i:s'),
                ];
            }
        }

        return $data;
    }

    private function submissionBelongsTo(string $email, string $submitterEmail, mixed $answers): bool
    {
        if (strcasecmp(trim($submitterEmail), $email) === 0) {
            return true;
        }

        $found = false;
        if (is_array($answers)) {
            array_walk_recursive($answers, static function (mixed $value) use ($email, &$found): void {
                $found = $found || (is_string($value) && strcasecmp(trim($value), $email) === 0);
            });
        }

        return $found;
    }

    private function deleteAccount(Request $request, Response $response, int $userId): Response
    {
        if ($this->settings->get('gdpr_account_deletion_enabled', '1') !== '1') {
            $this->session->flash('error', __('Account deletion is not enabled.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $body    = (array) $request->getParsedBody();
        $confirm = trim($this->stringInput($body, 'confirm'));

        if ($confirm !== 'DELETE') {
            $this->session->flash('error', __('Please type DELETE to confirm account deletion.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/delete')->withStatus(302);
        }

        $user = $this->users->findById($userId);
        if ($user === null) {
            $this->session->flash('error', __('User not found.'));
            return $response->withHeader('Location', $this->loginUrl())->withStatus(302);
        }

        if (!$this->canDeleteOwnAccount($user)) {
            $this->session->flash('error', __('You cannot delete your own account.'));
            return $response->withHeader('Location', $this->accountPrefix() . '/profile')->withStatus(302);
        }

        $this->avatars->delete($user->getAvatar());
        $this->pageCache->flush();

        $this->subscriptionService->endForDeletedUser($userId);

        // Unsubscribe from newsletter
        if ($this->subscribers !== null) {
            // A sign-up made before the account existed carries only the address.
            $subscriptions = [
                $this->subscribers->findByUserId($userId),
                $user->getEmailVerifiedAt() !== null ? $this->subscribers->findByEmail((string) $user->getEmail()) : null,
            ];
            foreach (array_filter($subscriptions) as $subscriber) {
                $subscriber->setStatus('unsubscribed');
                $subscriber->setTags([]);
                $this->subscribers->save($subscriber);
            }
        }

        // Anonymize user (GDPR) — preserve orders, keep email
        $this->db->update(VL_DB_PREFIX . 'users', [
            'name'                          => 'Deleted User',
            'password'                      => bin2hex(random_bytes(32)),
            'avatar'                        => null,
            'is_active'                     => 0,
            'email_verified_at'             => null,
            'verification_token'            => null,
            'verification_token_expires_at' => null,
            'billing_address'               => null,
            'shipping_address'              => null,
            // The provider link would let a deleted account log in again.
            'bio'                           => null,
            'display_name'                  => null,
            'sso_provider'                  => null,
            'sso_provider_id'               => null,
            'two_factor_enabled'            => 0,
            'two_factor_secret'             => null,
            'two_factor_recovery_codes'     => null,
            'session_version'               => $user->getSessionVersion() + 1,
            'updated_at'                    => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], ['id' => $userId]);
        $this->db->delete(VL_DB_PREFIX . 'password_resets', ['user_id' => $userId]);

        // Anonymize comments (GDPR) — keep email
        $this->db->update(VL_DB_PREFIX . 'comments', [
            'author_name'  => 'Deleted User',
            'author_ip'    => null,
            'author_url'   => null,
            'user_id'      => null,
        ], ['user_id' => $userId]);

        // Detach user from orders (orders preserved, user_id set to null)
        $this->db->update(VL_DB_PREFIX . 'orders', [
            'user_id' => null,
        ], ['user_id' => $userId]);

        // Clear session
        $this->session->destroy();

        $this->session->flash('info', __('Your account has been deleted. Your order history has been preserved.'));
        return $response->withHeader('Location', '/')->withStatus(302);
    }

    /**
     * Staff accounts are managed from the admin panel: deleting one here would
     * bypass the self-deletion guard on /admin/users and can lock the site out.
     */
    private function canDeleteOwnAccount(User $user): bool
    {
        foreach ($user->getRoles() as $role) {
            if ($role !== 'subscriber') {
                return false;
            }
        }

        return true;
    }

    private function fetchUser(int $userId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT id, email, name AS username FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
            [$userId],
        );
        return $row !== false ? $row : null;
    }

    private function sendSubscriptionMail(string $type, int $userId, string $planName, ?string $expiresAt = null): void
    {
        if ($this->mailer === null) {
            return;
        }

        $user = $this->fetchUser($userId);
        if ($user === null) {
            return;
        }

        $currencySymbol = $this->settings->get('shop_currency_symbol', '$');

        $context = [
            'plan_name'       => $planName,
            'name'            => $user['username'] ?? '',
            'expires_at'      => $expiresAt,
            'amount'          => null,
            'currency_symbol' => $currencySymbol,
        ];

        $template = 'mail/subscription-cancelled';
        $subject  = 'Your subscription has been cancelled';

        try {
            $recipientLocale = $this->settings->get('default_locale', 'en');
            if ($userId) {
                $userEntity = $this->users->findById($userId);
                if ($userEntity) {
                    $recipientLocale = $userEntity->getLocale();
                }
            }
            $membershipPrefix          = trim((string) $this->settings->get('routing_membership_prefix', '/membership'));
            $context['membership_url'] = absolute_url('/' . ltrim($membershipPrefix !== '' ? $membershipPrefix : '/membership', '/'), [], ['lang' => $recipientLocale]);
            $this->mailer->sendTemplate($user['email'], $subject, $template, $context, locale: $recipientLocale, recipientType: 'customer');
        } catch (\Throwable $e) {
            error_log('Failed to send subscription mail: ' . $e->getMessage());
        }

        $adminEmail = $this->settings->get('site_email', '');
        if ($adminEmail !== '') {
            try {
                $adminLocale  = $this->settings->get('locale', 'en');
                $adminSubject = $this->mailer->getTranslator()->get('[:plan] User cancelled subscription', [':plan' => $planName], $adminLocale);
                $this->mailer->sendTemplate($adminEmail, $adminSubject, $template, $context, locale: $adminLocale, recipientType: 'admin');
            } catch (\Throwable $e) {
                error_log('Failed to send admin subscription mail: ' . $e->getMessage());
            }
        }
    }

    private function getCountries(): array
    {
        $countries = [
            'AF' => 'Afghanistan', 'AL' => 'Albania', 'DZ' => 'Algeria', 'AD' => 'Andorra',
            'AO' => 'Angola', 'AG' => 'Antigua and Barbuda', 'AR' => 'Argentina', 'AM' => 'Armenia',
            'AU' => 'Australia', 'AT' => 'Austria', 'AZ' => 'Azerbaijan', 'BS' => 'Bahamas',
            'BH' => 'Bahrain', 'BD' => 'Bangladesh', 'BB' => 'Barbados', 'BY' => 'Belarus',
            'BE' => 'Belgium', 'BZ' => 'Belize', 'BJ' => 'Benin', 'BT' => 'Bhutan',
            'BO' => 'Bolivia', 'BA' => 'Bosnia and Herzegovina', 'BW' => 'Botswana', 'BR' => 'Brazil',
            'BN' => 'Brunei', 'BG' => 'Bulgaria', 'BF' => 'Burkina Faso', 'BI' => 'Burundi',
            'CV' => 'Cabo Verde', 'KH' => 'Cambodia', 'CM' => 'Cameroon', 'CA' => 'Canada',
            'CF' => 'Central African Republic', 'TD' => 'Chad', 'CL' => 'Chile', 'CN' => 'China',
            'CO' => 'Colombia', 'KM' => 'Comoros', 'CD' => 'Congo (DRC)', 'CG' => 'Congo (Republic)',
            'CR' => 'Costa Rica', 'HR' => 'Croatia', 'CU' => 'Cuba', 'CY' => 'Cyprus',
            'CZ' => 'Czech Republic', 'DK' => 'Denmark', 'DJ' => 'Djibouti', 'DM' => 'Dominica',
            'DO' => 'Dominican Republic', 'EC' => 'Ecuador', 'EG' => 'Egypt', 'SV' => 'El Salvador',
            'GQ' => 'Equatorial Guinea', 'ER' => 'Eritrea', 'EE' => 'Estonia', 'SZ' => 'Eswatini',
            'ET' => 'Ethiopia', 'FJ' => 'Fiji', 'FI' => 'Finland', 'FR' => 'France',
            'GA' => 'Gabon', 'GM' => 'Gambia', 'GE' => 'Georgia', 'DE' => 'Germany',
            'GH' => 'Ghana', 'GR' => 'Greece', 'GD' => 'Grenada', 'GT' => 'Guatemala',
            'GN' => 'Guinea', 'GW' => 'Guinea-Bissau', 'GY' => 'Guyana', 'HT' => 'Haiti',
            'HN' => 'Honduras', 'HU' => 'Hungary', 'IS' => 'Iceland', 'IN' => 'India',
            'ID' => 'Indonesia', 'IR' => 'Iran', 'IQ' => 'Iraq', 'IE' => 'Ireland',
            'IL' => 'Israel', 'IT' => 'Italy', 'JM' => 'Jamaica', 'JP' => 'Japan',
            'JO' => 'Jordan', 'KZ' => 'Kazakhstan', 'KE' => 'Kenya', 'KI' => 'Kiribati',
            'KW' => 'Kuwait', 'KG' => 'Kyrgyzstan', 'LA' => 'Laos', 'LV' => 'Latvia',
            'LB' => 'Lebanon', 'LS' => 'Lesotho', 'LR' => 'Liberia', 'LY' => 'Libya',
            'LI' => 'Liechtenstein', 'LT' => 'Lithuania', 'LU' => 'Luxembourg', 'MG' => 'Madagascar',
            'MW' => 'Malawi', 'MY' => 'Malaysia', 'MV' => 'Maldives', 'ML' => 'Mali',
            'MT' => 'Malta', 'MH' => 'Marshall Islands', 'MR' => 'Mauritania', 'MU' => 'Mauritius',
            'MX' => 'Mexico', 'FM' => 'Micronesia', 'MD' => 'Moldova', 'MC' => 'Monaco',
            'MN' => 'Mongolia', 'ME' => 'Montenegro', 'MA' => 'Morocco', 'MZ' => 'Mozambique',
            'MM' => 'Myanmar', 'NA' => 'Namibia', 'NR' => 'Nauru', 'NP' => 'Nepal',
            'NL' => 'Netherlands', 'NZ' => 'New Zealand', 'NI' => 'Nicaragua', 'NE' => 'Niger',
            'NG' => 'Nigeria', 'NO' => 'Norway', 'OM' => 'Oman', 'PK' => 'Pakistan',
            'PW' => 'Palau', 'PA' => 'Panama', 'PG' => 'Papua New Guinea', 'PY' => 'Paraguay',
            'PE' => 'Peru', 'PH' => 'Philippines', 'PL' => 'Poland', 'PT' => 'Portugal',
            'QA' => 'Qatar', 'RO' => 'Romania', 'RU' => 'Russia', 'RW' => 'Rwanda',
            'KN' => 'Saint Kitts and Nevis', 'LC' => 'Saint Lucia', 'VC' => 'Saint Vincent and the Grenadines',
            'WS' => 'Samoa', 'SM' => 'San Marino', 'ST' => 'Sao Tome and Principe', 'SA' => 'Saudi Arabia',
            'SN' => 'Senegal', 'RS' => 'Serbia', 'SC' => 'Seychelles', 'SL' => 'Sierra Leone',
            'SG' => 'Singapore', 'SK' => 'Slovakia', 'SI' => 'Slovenia', 'SB' => 'Solomon Islands',
            'SO' => 'Somalia', 'ZA' => 'South Africa', 'SS' => 'South Sudan', 'ES' => 'Spain',
            'LK' => 'Sri Lanka', 'SD' => 'Sudan', 'SR' => 'Suriname', 'SE' => 'Sweden',
            'CH' => 'Switzerland', 'SY' => 'Syria', 'TW' => 'Taiwan', 'TJ' => 'Tajikistan',
            'TZ' => 'Tanzania', 'TH' => 'Thailand', 'TL' => 'Timor-Leste', 'TG' => 'Togo',
            'TO' => 'Tonga', 'TT' => 'Trinidad and Tobago', 'TN' => 'Tunisia', 'TR' => 'Türkiye',
            'TM' => 'Turkmenistan', 'TV' => 'Tuvalu', 'UG' => 'Uganda', 'UA' => 'Ukraine',
            'AE' => 'United Arab Emirates', 'GB' => 'United Kingdom', 'US' => 'United States',
            'UY' => 'Uruguay', 'UZ' => 'Uzbekistan', 'VU' => 'Vanuatu', 'VE' => 'Venezuela',
            'VN' => 'Vietnam', 'YE' => 'Yemen', 'ZM' => 'Zambia', 'ZW' => 'Zimbabwe',
        ];
        asort($countries);
        return $countries;
    }

    /**
     * Free-text PII stored on the user profile billing/shipping JSON that is
     * encrypted at rest. Plaintext: city, state, postcode, country.
     */
    private const TWO_FACTOR_SETUP_SESSION_KEY = 'two_factor_setup_secret';

    private const USER_ADDRESS_ENCRYPTED_FIELDS = ['first_name', 'last_name', 'phone', 'company', 'address_1', 'address_2'];

    /**
     * @param array<string,mixed> $address
     * @return array<string,mixed>
     */
    private function encryptUserAddressFields(array $address): array
    {
        if ($this->encrypter === null) {
            return $address;
        }
        foreach (self::USER_ADDRESS_ENCRYPTED_FIELDS as $field) {
            if (isset($address[$field]) && $address[$field] !== '') {
                $address[$field] = $this->encrypter->encrypt((string) $address[$field]);
            }
        }
        return $address;
    }

    /**
     * @param array<string,mixed> $address
     * @return array<string,mixed>
     */
    private function decryptUserAddressFields(array $address): array
    {
        if ($this->encrypter === null || $address === []) {
            return $address;
        }
        foreach (self::USER_ADDRESS_ENCRYPTED_FIELDS as $field) {
            if (isset($address[$field]) && $address[$field] !== '') {
                $address[$field] = $this->encrypter->decrypt((string) $address[$field]);
            }
        }
        return $address;
    }
}
