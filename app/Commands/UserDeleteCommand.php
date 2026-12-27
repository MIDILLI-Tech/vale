<?php

declare(strict_types=1);

namespace ValeApp\App\Commands;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Infrastructure\Auth\PasswordHasher;
use ValeApp\Infrastructure\Media\AvatarStorage;
use ValeApp\Infrastructure\Persistence\UserContentTransfer;

final class UserDeleteCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly PasswordHasher $hasher,
        private readonly ?AvatarStorage $avatars = null,
        private readonly ?SubscriptionService $subscriptions = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('user:delete')
            ->setDescription('Delete a user by email')
            ->addOption('email', null, InputOption::VALUE_OPTIONAL, 'User email address')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Force delete without confirmation')
            ->addOption('reassign-to', null, InputOption::VALUE_REQUIRED, 'Email of the user who takes over posts and media (with --force)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would happen without deleting anything');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $email = $input->getOption('email');
        if (!$email) {
            $question = new Question('Email: ');
            $email    = $this->getHelper('question')->ask($input, $output, $question);
        }

        if (!$email) {
            $output->writeln('<error>Email is required.</error>');
            return Command::FAILURE;
        }

        $user = $this->connection->fetchAssociative(
            'SELECT id, name, email FROM ' . VL_DB_PREFIX . 'users' . ' WHERE email = ?',
            [$email],
        );

        if (!$user) {
            $output->writeln("<error>User with email '{$email}' not found.</error>");
            return Command::FAILURE;
        }

        $force  = $input->getOption('force');
        $dryRun = (bool) $input->getOption('dry-run');

        if (!$force && !$dryRun) {
            $confirmQuestion = new ConfirmationQuestion(
                sprintf(
                    'Delete user "%s" (%s)? [y/N]: ',
                    $user['name'],
                    $user['email']
                ),
                false
            );
            $confirmed = $this->getHelper('question')->ask($input, $output, $confirmQuestion);

            if (!$confirmed) {
                $output->writeln('<info>Operation cancelled.</info>');
                return Command::SUCCESS;
            }
        }

        $heirId = null;
        if ($force) {
            $heirEmail = (string) $input->getOption('reassign-to');
            if ($heirEmail !== '') {
                $heirId = (int) $this->connection->fetchOne(
                    'SELECT id FROM ' . VL_DB_PREFIX . 'users WHERE email = ? AND id <> ?',
                    [$heirEmail, $user['id']],
                );
                if ($heirId === 0) {
                    $output->writeln("<error>User with email '{$heirEmail}' cannot take over the content.</error>");
                    return Command::FAILURE;
                }
            } else {
                $owned = (new UserContentTransfer($this->connection))->countOwned((int) $user['id']);
                if ($owned > 0) {
                    $output->writeln("<error>The user owns {$owned} post(s) or media file(s). Name their new owner with --reassign-to=EMAIL.</error>");
                    return Command::FAILURE;
                }
            }
        }

        if ($dryRun) {
            $action = $force ? 'permanently deleted' : 'anonymized (soft-deleted)';
            $output->writeln(sprintf(
                "<comment>Dry run: user '%s' (%s) would be %s. No changes were made.</comment>",
                $user['name'],
                $user['email'],
                $action
            ));
            return Command::SUCCESS;
        }

        // Read it first: both branches below clear or remove the row.
        $avatar = $this->connection->fetchOne(
            'SELECT avatar FROM ' . VL_DB_PREFIX . 'users WHERE id = ?',
            [$user['id']],
        );

        $userId = (int) $user['id'];
        $email  = (string) $user['email'];

        if ($force) {
            $this->endSubscriptions($userId);
            $this->connection->transactional(function () use ($userId, $email, $heirId): void {
                if ($heirId !== null) {
                    (new UserContentTransfer($this->connection))->transfer($userId, $heirId);
                }
                $this->connection->delete(VL_DB_PREFIX . 'password_resets', ['user_id' => $userId]);
                $this->cleanupReferences($userId, $email);
                $this->connection->delete(VL_DB_PREFIX . 'user_roles', ['user_id' => $userId]);
                $this->connection->delete(VL_DB_PREFIX . 'users', ['id' => $userId]);
            });
            $this->avatars?->delete($avatar === false ? null : (string) $avatar);
            $output->writeln("<info>User '{$user['name']}' permanently deleted.</info>");
        } else {
            $anonymizedEmail = 'deleted-' . $user['id'] . '-' . bin2hex(random_bytes(8)) . '@anonymized.invalid';
            $this->endSubscriptions($userId);

            $this->connection->transactional(function () use ($userId, $email, $anonymizedEmail): void {
                $this->connection->update(VL_DB_PREFIX . 'users', [
                    'name'                          => 'Deleted User',
                    'email'                         => $anonymizedEmail,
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
                    'updated_at'                    => date('Y-m-d H:i:s'),
                ], ['id' => $userId]);

                $this->connection->executeStatement(
                    'UPDATE ' . VL_DB_PREFIX . 'users SET session_version = session_version + 1 WHERE id = ?',
                    [$userId],
                );
                $this->connection->delete(VL_DB_PREFIX . 'password_resets', ['user_id' => $userId]);
                $this->cleanupReferences($userId, $email);
            });

            $this->avatars?->delete($avatar === false ? null : (string) $avatar);

            $output->writeln("<info>User '{$user['name']}' anonymized (soft-deleted).</info>");
        }

        return Command::SUCCESS;
    }

    private function endSubscriptions(int $userId): void
    {
        if ($this->subscriptions !== null) {
            $this->subscriptions->endForDeletedUser($userId);

            return;
        }

        $this->connection->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'user_subscriptions SET status = ?, updated_at = ? WHERE user_id = ? AND status IN (?, ?, ?, ?)',
            ['cancelled', date('Y-m-d H:i:s'), $userId, 'active', 'trialing', 'cancelling', 'past_due'],
        );
    }

    private function cleanupReferences(int $userId, string $email): void
    {
        $this->connection->update(VL_DB_PREFIX . 'comments', [
            'author_name'  => 'Deleted User',
            'author_ip'    => null,
            'author_url'   => null,
            'user_id'      => null,
        ], ['user_id' => $userId]);

        $this->connection->update(VL_DB_PREFIX . 'orders', [
            'user_id' => null,
        ], ['user_id' => $userId]);

        $this->connection->executeStatement(
            'UPDATE ' . VL_DB_PREFIX . 'newsletter_subscribers SET status = ? WHERE user_id = ? OR LOWER(email) = ?',
            ['unsubscribed', $userId, strtolower($email)],
        );
    }
}
