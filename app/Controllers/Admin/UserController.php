<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Admin;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use ValeApp\Application\Auth\PasswordPolicy;
use ValeApp\Application\Auth\RegisterUseCase;
use ValeApp\Application\Auth\TwoFactorService;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Application\Webhook\OutboundWebhookService;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Exception\ValidationException;
use ValeApp\Domain\Shared\ValueObject\Email;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\User\Entity\User;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;
use ValeApp\Infrastructure\Auth\PasswordHasher;
use ValeApp\Infrastructure\Cache\AdminSearchCache;
use ValeApp\Infrastructure\Cache\PageCache;
use ValeApp\Infrastructure\Media\AvatarStorage;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Persistence\UserContentTransfer;
use ValeApp\Infrastructure\Security\ApiTokenGuard;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

/**
 * Admin panel: user management CRUD.
 */
final class UserController
{
    public function __construct(
        private readonly Translator $translator,
        private readonly Twig $twig,
        private readonly UserRepositoryInterface $users,
        private readonly RegisterUseCase $registerUseCase,
        private readonly PasswordHasher $hasher,
        private readonly SessionManager $session,
        private readonly Connection $db,
        private readonly DbalSettingsRepository $settings,
        private readonly TwoFactorService $twoFactorService,
        private readonly MailService $mail,
        private readonly EventDispatcherInterface $events,
        private readonly OutboundWebhookService $webhookService,
        private readonly AdminSearchCache $searchCache,
        private readonly AvatarStorage $avatars,
        private readonly PageCache $pageCache,
        private readonly SubscriptionService $subscriptions,
    ) {
    }

    /**
     * GET /admin/users — List all users.
     */
    public function index(Request $request, Response $response): Response
    {
        $params  = $request->getQueryParams();
        $filters = [];
        if (!empty($params['search'])) {
            $filters['search'] = $params['search'];
        }

        $baseCount  = $this->users->count();
        $clientSide = $baseCount <= client_side_search_fetch_limit();

        if ($clientSide) {
            $pagination = new Pagination(1, 100000);
            $users      = $this->users->findAll($pagination, $filters);
            $total      = !empty($filters['search']) ? $this->users->count($filters) : $baseCount;
        } else {
            $page       = max(1, (int) ($params['page'] ?? 1));
            $perPage    = max(1, min(100, (int) ($params['per_page'] ?? 20)));
            $pagination = new Pagination($page, $perPage, $params['sort'] ?? null, $params['dir'] ?? 'desc');

            $searchKey  = $this->userSearchKeyParts($filters, $pagination);
            $cached     = $searchKey !== null
                ? $this->searchCache->getObjects('user_search', $searchKey, [User::class])
                : null;
            $users      = $cached !== null ? $cached['items'] : null;

            if ($users === null) {
                $total = $this->users->count($filters);
                $users = $this->users->findAll($pagination, $filters);
                if ($searchKey !== null) {
                    $this->searchCache->setObjects('user_search', $searchKey, $total, $users, 120);
                }
            } else {
                $total = $cached['total'];
            }
        }

        $data = [
            'users'                    => $users,
            'roles'                    => $this->fetchAllRoles(),
            'total'                    => $total,
            'filters'                  => $params,
            'client_side'              => $clientSide,
            'page'                     => $clientSide ? 1 : $pagination->page,
            'per_page'                 => $clientSide ? 20 : $pagination->perPage,
            'base_url'                 => admin_url('/users'),
            'two_factor_global'        => $this->settings->get('two_factor_enabled_global', '0') === '1',
            'two_factor_forced_global' => $this->settings->get('two_factor_forced_global', '0')  === '1',
        ];

        if ($this->session->has('two_factor_new_codes')) {
            $data['two_factor_new_codes'] = $this->session->get('two_factor_new_codes');
            $this->session->remove('two_factor_new_codes');
        }

        return $this->twig->render($response, 'admin/users/index.twig', $data);
    }

    /**
     * GET /admin/users/create — Show create user form.
     */
    /**
     * POST /admin/users — Store new user.
     */
    public function store(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        $role = is_string($body['role'] ?? null) && $body['role'] !== '' ? $body['role'] : 'subscriber';

        if (!$this->mayAssignRole($role, (string) $request->getAttribute('user_role'))) {
            return $this->denyPrivileged($response);
        }

        try {
            $newUser = $this->registerUseCase->execute([
                'name'                  => $body['name']                  ?? '',
                'email'                 => $body['email']                 ?? '',
                'password'              => $body['password']              ?? '',
                'password_confirmation' => $body['password_confirmation'] ?? '',
                'role'                  => $role,
            ]);

            $newUser->setEmailVerifiedAt(new \DateTimeImmutable());
            $newUser->setVerificationToken(null);

            if (!empty($body['enable_2fa']) && $this->settings->get('two_factor_enabled_global', '0') === '1') {
                $secret = $this->twoFactorService->generateSecret();
                $newUser->setTwoFactorSecret($secret);
            }

            $this->users->save($newUser);
            $this->searchCache->bump('user_search');

            // Send welcome email
            try {
                $this->mail->sendTemplate(
                    (string) $newUser->getEmail(),
                    $this->settings->get('site_name', 'Vale') . ' — ' . __('Welcome to :site', [':site' => $this->settings->get('site_name', 'Vale')]),
                    'mail/welcome',
                    [
                        'name'      => $newUser->getName(),
                        'site_name' => $this->settings->get('site_name', 'Vale'),
                        'login_url' => absolute_url('/login', [], ['lang' => $newUser->getLocale()]),
                    ],
                    locale: $newUser->getLocale(),
                    recipientType: 'customer',
                );
            } catch (\Throwable) {
                // silent
            }

            $this->events->doAction('user.registered', $newUser);
            $this->session->set('flash_success', $this->translator->get('User created successfully.'));

            return $response
                ->withHeader('Location', admin_url('/users'))
                ->withStatus(302);
        } catch (ValidationException $e) {
            $messages = array_merge(...array_values($e->getErrors()));
            if ($messages !== []) {
                $this->session->set('flash_error', implode(' ', $messages));
            }

            return $response
                ->withHeader('Location', admin_url('/users'))
                ->withStatus(302);
        }
    }

    /**
     * PUT /admin/users/{id} — Update user.
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $user = $this->users->findById((int) $args['id']);

        if ($user === null) {
            return $response->withStatus(404);
        }

        $currentRole  = $request->getAttribute('user_role');
        $isSuperAdmin = $currentRole === 'super_admin';

        // Only super_admin can modify another super_admin account
        if ($user->hasRole('super_admin') && !$isSuperAdmin) {
            $this->session->set(
                'flash_error',
                $this->translator->get('Only a Super Admin can modify another Super Admin account.'),
            );
            return $response
                ->withHeader('Location', admin_url('/users'))
                ->withStatus(302);
        }

        // Same for admin accounts: a role that merely holds users.edit could
        // otherwise set an admin's password and take the account over.
        if ($user->hasRole('admin') && !$this->mayAssignRole('admin', (string) $currentRole)) {
            return $this->denyPrivileged($response);
        }

        $body   = (array) $request->getParsedBody();
        $errors = [];

        $requestedRole = $body['role'] ?? null;
        if (
            is_string($requestedRole)
            && !$user->hasRole($requestedRole)
            && !$this->mayAssignRole($requestedRole, (string) $currentRole)
        ) {
            return $this->denyPrivileged($response);
        }

        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        if ($name === '') {
            $errors['name'] = [$this->translator->get('Name is required.')];
        }

        $email = is_string($body['email'] ?? null) ? trim($body['email']) : '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = [$this->translator->get('A valid email is required.')];
        } else {
            $owner = $this->users->findByEmail(new Email($email));
            if ($owner !== null && $owner->getId() !== $user->getId()) {
                $errors['email'] = [$this->translator->get('This email is already in use.')];
            }
        }

        $newPassword = is_string($body['password'] ?? null) ? $body['password'] : '';

        // Whoever controls the password, the address or the second factor
        // controls the account and every permission it holds. Locking somebody
        // out or taking their role away needs the same standing.
        $isSelf       = (int) $user->getId() === (int) $request->getAttribute('user_id');
        $changesRole  = is_string($body['role'] ?? null) && !in_array($body['role'], $user->getRoles(), true);
        $changesLogin = $newPassword                          !== ''
            || strcasecmp($email, (string) $user->getEmail()) !== 0
            || !empty($body['disable_2fa'])
            || !empty($body['regenerate_2fa_codes'])
            || $changesRole
            || (!$isSelf && $user->isActive() === empty($body['is_active']));
        if ($changesLogin && !$this->mayControlAccount($user, (string) $currentRole)) {
            return $this->denyPrivileged($response);
        }

        $violation   = $newPassword !== '' ? PasswordPolicy::violation($newPassword) : null;
        if ($violation !== null) {
            $errors['password'] = [$violation];
        }

        if (!empty($errors)) {
            $this->session->set('flash_error', implode(' ', array_merge(...array_values($errors))));

            return $response
                ->withHeader('Location', admin_url('/users'))
                ->withStatus(302);
        }

        if (!empty($body['disable_2fa'])) {
            $user->setTwoFactorEnabled(false);
            $user->setTwoFactorSecret(null);
            $user->setTwoFactorRecoveryCodes([]);
            $user->incrementSessionVersion();
            $this->users->save($user);
            $this->searchCache->bump('user_search');

            $msg = $this->settings->get('two_factor_forced_global', '0') === '1'
                ? 'Two-factor authentication reset for this user.'
                : 'Two-factor authentication disabled for this user.';

            $this->session->set('flash_success', $this->translator->get($msg));
            return $response
                ->withHeader('Location', admin_url('/users'))
                ->withStatus(302);
        }

        if (!empty($body['regenerate_2fa_codes'])) {
            $codes = [];
            for ($i = 0; $i < 8; $i++) {
                $codes[] = bin2hex(random_bytes(5));
            }
            $user->setTwoFactorRecoveryCodes($codes);
            $user->incrementSessionVersion();
            $this->users->save($user);
            $this->searchCache->bump('user_search');
            $this->session->set('two_factor_new_codes', $codes);
            $this->session->set('flash_success', $this->translator->get('Recovery codes regenerated for this user.'));
            return $response
                ->withHeader('Location', admin_url('/users'))
                ->withStatus(302);
        }

        $user->setName($name);
        $user->setEmail(new Email($email));
        $wasActive = $user->isActive();
        // Nobody can lock themselves out by unticking their own account.
        $user->setIsActive($isSelf || !empty($body['is_active']));
        $user->setLocale($body['locale'] ?? 'en');

        $avatarChanged = false;

        if (!empty($body['remove_avatar'])) {
            $this->avatars->delete($user->getAvatar());
            $user->setAvatar(null);
            $avatarChanged = true;
        } else {
            $avatarFile = $request->getUploadedFiles()['avatar'] ?? null;
            if ($avatarFile instanceof \Psr\Http\Message\UploadedFileInterface && $avatarFile->getError() === UPLOAD_ERR_OK) {
                try {
                    $maxKb      = AvatarStorage::maxKilobytes((int) $this->settings->get('avatar_max_kb', '1024'));
                    $avatarPath = $this->avatars->store($avatarFile, $maxKb * 1024);
                } catch (\Throwable $e) {
                    $this->session->set('flash_error', e($e->getMessage()));

                    return $response
                        ->withHeader('Location', admin_url('/users'))
                        ->withStatus(302);
                }

                $this->avatars->delete($user->getAvatar());
                $user->setAvatar($avatarPath);
                $avatarChanged = true;
            }
        }

        if ($newPassword !== '') {
            $user->setPassword($this->hasher->hash($newPassword));
        }

        $previousRoles = $user->getRoles();
        $newRole       = $body['role'] ?? $previousRoles[0] ?? 'subscriber';

        // Only super_admin can assign the super_admin role, only admins the admin role
        if (!is_string($newRole) || !$this->mayAssignRole($newRole, (string) $currentRole)) {
            $newRole = $previousRoles[0] ?? 'subscriber';
        }

        $user->setRoles([$newRole]);

        // Invalidate this user's sessions when credentials, permissions or access changed
        if (
            !in_array($newRole, $previousRoles, true)
            || $newPassword !== ''
            || (!$user->isActive() && $wasActive)
        ) {
            $user->incrementSessionVersion();
        }

        if (!empty($body['enable_2fa']) && $this->settings->get('two_factor_enabled_global', '0') === '1' && !$user->isTwoFactorEnabled()) {
            $secret = $this->twoFactorService->generateSecret();
            $user->setTwoFactorSecret($secret);
            // We don't enable it here. The user will be forced to set it up on their next login.
        }

        if ($user->getEmailVerifiedAt() === null) {
            $user->setEmailVerifiedAt(new \DateTimeImmutable());
            $user->setVerificationToken(null);
        }

        $this->users->save($user);

        if ($newPassword !== '' && !$isSelf) {
            ApiTokenGuard::revokeAll($this->db, (int) $user->getId());
        }

        if ($avatarChanged) {
            // Cached pages embed the previous avatar URL, whose file no longer exists.
            $this->pageCache->flush();
        }

        $this->searchCache->bump('user_search');

        $this->session->set('flash_success', $this->translator->get('User updated successfully.'));

        return $response
            ->withHeader('Location', admin_url('/users'))
            ->withStatus(302);
    }

    /** POST /admin/bulk/users */
    public function bulkAction(Request $request, Response $response): Response
    {
        $body   = (array) $request->getParsedBody();
        $rawIds = $body['ids'] ?? '[]';
        if (is_string($rawIds) && str_contains($rawIds, ',')) {
            $ids = array_filter(array_map('intval', explode(',', $rawIds)));
        } else {
            $ids = array_filter(array_map('intval', is_array($rawIds) ? $rawIds : (array) json_decode((string) $rawIds, true)));
        }
        $action = $body['action'] ?? '';

        if ($ids === []) {
            $this->session->set('flash_error', $this->translator->get('No items selected.'));
            return $response->withHeader('Location', admin_url('/users'))->withStatus(302);
        }

        $currentUserId = (int) $this->session->get('user_id');
        $currentRole   = $this->session->get('user_role');
        $count         = 0;

        // The route only asks for users.list, the actions need more than that.
        $permission = match ($action) {
            'delete', 'anonymize'    => 'users.delete',
            'activate', 'deactivate' => 'users.edit',
            default                  => null,
        };
        if (
            $permission === null
            || ($currentRole !== 'super_admin' && !in_array($permission, (array) $this->session->get('user_permissions', []), true))
        ) {
            return $this->denyPrivileged($response);
        }

        foreach ($ids as $id) {
            $id   = (int) $id;
            if ($id === $currentUserId) {
                continue;
            } // Prevent bulk action on self

            $user = $this->users->findById($id);
            if ($user === null) {
                continue;
            }

            // Only super_admin can modify another super_admin account
            if ($user->hasRole('super_admin') && $currentRole !== 'super_admin') {
                continue;
            }
            if ($user->hasRole('admin') && !$this->mayAssignRole('admin', (string) $currentRole)) {
                continue;
            }
            if (!$this->mayControlAccount($user, (string) $currentRole)) {
                continue;
            }

            if ($action === 'delete') {
                $this->deleteUser($user);
                $count++;
            } elseif ($action === 'anonymize') {
                $this->anonymizeUser($id);
                $count++;
            } elseif (in_array($action, ['activate', 'deactivate'], true)) {
                $user->setIsActive($action === 'activate');
                if ($action === 'deactivate') {
                    $user->incrementSessionVersion();
                } elseif ($user->getEmailVerifiedAt() === null) {
                    // Login refuses unverified addresses, so activating has to vouch for it
                    // exactly like the edit form does.
                    $user->setEmailVerifiedAt(new \DateTimeImmutable());
                }
                // An open link must not undo the decision later.
                $user->setVerificationToken(null);
                $user->setVerificationTokenExpiresAt(null);
                $this->users->save($user);
                $count++;
            }
        }
        $this->searchCache->bump('user_search');

        $this->session->set('flash_success', $this->translator->get(':count user(s) updated.', [':count' => (string) $count]));
        return $response->withHeader('Location', admin_url('/users'))->withStatus(302);
    }

    /**
     * DELETE /admin/users/{id} — Delete user.
     */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $targetId      = (int) $args['id'];
        $currentUserId = $request->getAttribute('user_id');
        $currentRole   = $request->getAttribute('user_role');

        $user = $this->users->findById($targetId);
        if ($user === null) {
            return $response->withStatus(404);
        }

        // Prevent self-deletion
        if ($targetId === $currentUserId) {
            $this->session->set('flash_error', $this->translator->get('You cannot delete your own account.'));
            return $response
                ->withHeader('Location', admin_url('/users'))
                ->withStatus(302);
        }

        // Only super_admin can delete another super_admin account
        if ($user->hasRole('super_admin') && $currentRole !== 'super_admin') {
            $this->session->set(
                'flash_error',
                $this->translator->get('Only a Super Admin can delete another Super Admin account.'),
            );
            return $response
                ->withHeader('Location', admin_url('/users'))
                ->withStatus(302);
        }

        if ($user->hasRole('admin') && !$this->mayAssignRole('admin', (string) $currentRole)) {
            return $this->denyPrivileged($response);
        }
        if (!$this->mayControlAccount($user, (string) $currentRole)) {
            return $this->denyPrivileged($response);
        }

        $this->deleteUser($user);
        $this->searchCache->bump('user_search');
        $this->session->set('flash_success', $this->translator->get('User deleted. Posts and media were moved to your account, comments anonymized, orders preserved.'));

        return $response
            ->withHeader('Location', admin_url('/users'))
            ->withStatus(302);
    }

    /**
     * POST /admin/users/{id}/anonymize — Anonymize user data (GDPR).
     */
    public function anonymize(Request $request, Response $response, array $args): Response
    {
        $targetId      = (int) $args['id'];
        $currentUserId = $request->getAttribute('user_id');
        $currentRole   = $request->getAttribute('user_role');

        $user = $this->users->findById($targetId);
        if ($user === null) {
            return $response->withStatus(404);
        }

        if ($targetId === $currentUserId) {
            $this->session->set('flash_error', $this->translator->get('You cannot anonymize your own account.'));
            return $response->withHeader('Location', admin_url('/users'))->withStatus(302);
        }

        if ($user->hasRole('super_admin') && $currentRole !== 'super_admin') {
            $this->session->set(
                'flash_error',
                $this->translator->get('Only a Super Admin can anonymize another Super Admin account.'),
            );
            return $response->withHeader('Location', admin_url('/users'))->withStatus(302);
        }

        if ($user->hasRole('admin') && !$this->mayAssignRole('admin', (string) $currentRole)) {
            return $this->denyPrivileged($response);
        }
        if (!$this->mayControlAccount($user, (string) $currentRole)) {
            return $this->denyPrivileged($response);
        }

        $this->anonymizeUser($targetId);
        $this->searchCache->bump('user_search');

        $this->session->set('flash_success', $this->translator->get('User anonymized. Email preserved for record continuity.'));
        return $response->withHeader('Location', admin_url('/users'))->withStatus(302);
    }

    /**
     * super_admin is reserved for super admins, admin for admins and super admins.
     * Any other role may only be handed out by someone who holds its permissions.
     */
    private function mayAssignRole(string $role, string $currentRole): bool
    {
        return match ($role) {
            'super_admin' => $currentRole === 'super_admin',
            'admin'       => in_array($currentRole, ['super_admin', 'admin'], true),
            default       => in_array($currentRole, ['super_admin', $role], true) || $this->holdsPermissionsOf($role),
        };
    }

    private function holdsPermissionsOf(string $role): bool
    {
        $held = (array) $this->session->get('user_permissions', []);

        return array_diff($this->rolePermissions($role), $held) === [];
    }

    private function mayControlAccount(User $user, string $currentRole): bool
    {
        foreach ($user->getRoles() as $role) {
            if (!$this->mayAssignRole($role, $currentRole)) {
                return false;
            }
        }

        return true;
    }

    /** @return string[] */
    private function rolePermissions(string $role): array
    {
        $prefix = VL_DB_PREFIX;

        return $this->db->fetchFirstColumn(
            "SELECT p.slug
             FROM {$prefix}permissions p
             INNER JOIN {$prefix}role_permissions rp ON rp.permission_id = p.id
             INNER JOIN {$prefix}roles r ON r.id = rp.role_id
             WHERE r.slug = ?",
            [$role],
        );
    }

    private function denyPrivileged(Response $response): Response
    {
        $this->session->set('flash_error', $this->translator->get('You do not have permission to access this resource.'));

        return $response->withHeader('Location', admin_url('/users'))->withStatus(302);
    }

    /** Hard delete; comments and orders survive without the personal reference. */
    private function deleteUser(User $user): void
    {
        $userId = (int) $user->getId();

        $this->subscriptions->endForDeletedUser($userId);

        $this->db->transactional(function () use ($userId): void {
            (new UserContentTransfer($this->db))->transfer($userId, (int) $this->session->get('user_id'));

            $this->db->update(VL_DB_PREFIX . 'comments', [
                'author_name'  => 'Deleted User',
                'author_ip'    => null,
                'author_url'   => null,
                'user_id'      => null,
            ], ['user_id' => $userId]);

            $this->db->update(VL_DB_PREFIX . 'orders', [
                'user_id' => null,
            ], ['user_id' => $userId]);

            $this->users->delete($userId);
        });

        $this->avatars->delete($user->getAvatar());
        // Cached pages may still show the old author.
        $this->pageCache->flush();
    }

    private function anonymizeUser(int $userId): void
    {
        $row = $this->db->fetchAssociative(
            'SELECT avatar, email FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
            [$userId],
        ) ?: [];
        $email = (string) ($row['email'] ?? '');
        $this->avatars->delete(isset($row['avatar']) ? (string) $row['avatar'] : null);

        // Anonymize user — keep email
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
            'bio'                           => null,
            'display_name'                  => null,
            'sso_provider'                  => null,
            'sso_provider_id'               => null,
            'two_factor_enabled'            => 0,
            'two_factor_secret'             => null,
            'two_factor_recovery_codes'     => null,
            'updated_at'                    => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ], ['id' => $userId]);

        $this->db->delete(VL_DB_PREFIX . 'password_resets', ['user_id' => $userId]);
        ApiTokenGuard::revokeAll($this->db, $userId);

        // Kill any active sessions for this user
        $this->db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'users SET session_version = session_version + 1 WHERE id = ?',
            [$userId],
        );

        // Anonymize comments — keep email
        $this->db->update(VL_DB_PREFIX . 'comments', [
            'author_name'  => 'Deleted User',
            'author_ip'    => null,
            'author_url'   => null,
            'user_id'      => null,
        ], ['user_id' => $userId]);

        $this->subscriptions->endForDeletedUser($userId);

        // Unsubscribe from newsletter
        $this->db->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'newsletter_subscribers SET status = ? WHERE user_id = ? OR LOWER(email) = ?',
            ['unsubscribed', $userId, strtolower($email)],
        );

        // Detach user from orders
        $this->db->update(VL_DB_PREFIX . 'orders', [
            'user_id' => null,
        ], ['user_id' => $userId]);
    }

    /** @return array<array{id: int, slug: string, name: string}> */
    private function fetchAllRoles(): array
    {
        return $this->db->fetchAllAssociative('SELECT id, slug, name FROM ' . VL_DB_PREFIX . 'roles' . ' ORDER BY id');
    }

    /**
     * Build cache key parts when a server-side search/filter is active.
     * Returns null for unfiltered views (handled client-side).
     *
     * @return array<string, mixed>|null
     */
    private function userSearchKeyParts(array $filters, Pagination $pagination): ?array
    {
        $search = trim($filters['search'] ?? '');
        $role   = $filters['role'] ?? '';
        if ($search === '' && $role === '') {
            return null;
        }
        return [
            'v'        => 1,
            'search'   => $search,
            'role'     => $role,
            'sort'     => $pagination->sortBy  ?? '',
            'dir'      => $pagination->sortDir ?? 'desc',
            'page'     => $pagination->page,
            'perPage'  => $pagination->perPage,
        ];
    }
}
