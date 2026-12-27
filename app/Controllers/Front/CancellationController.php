<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Front;

use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Infrastructure\Translation\Translator;

/**
 * Public cancellation button for consumer contracts with ongoing obligations
 * (Germany, §312k BGB). Every visitor reaches the page without signing in:
 * the subscription is resolved from the order number plus the billing email,
 * cancelled at the gateway and confirmed on screen and by email.
 */
final class CancellationController
{
    public function __construct(
        private readonly Twig $twig,
        private readonly SubscriptionService $subscriptions,
        private readonly SettingsRepositoryInterface $settings,
        private readonly MailService $mail,
        private readonly Translator $translator,
        private readonly Connection $db,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->isEnabled()) {
            return $this->twig->render($response->withStatus(404), 'errors/404.twig');
        }

        $query = $request->getQueryParams();

        return $this->render($response, [
            'errors'       => [],
            'old'          => ['order_number' => trim((string) ($query['order'] ?? '')), 'email' => ''],
            'confirmation' => null,
        ]);
    }

    public function submit(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        if (!$this->isEnabled()) {
            return $this->twig->render($response->withStatus(404), 'errors/404.twig');
        }

        $body = (array) $request->getParsedBody();

        $old         = [
            'order_number' => trim((string) ($body['order_number'] ?? '')),
            'email'        => trim((string) ($body['email'] ?? '')),
        ];
        $errors = $this->validate($old);

        if ($errors !== []) {
            return $this->render($response->withStatus(422), [
                'errors'       => $errors,
                'old'          => $old,
                'confirmation' => null,
            ]);
        }

        $order        = $this->findSubscriptionOrder($old['order_number']);
        $gatewaySubId = (string) ($order['subscription_id'] ?? '');
        $subscription = $order === null || $gatewaySubId === '' ? null : $this->subscriptions->findByGatewayId($gatewaySubId);

        if ($order === null || $subscription === null || !$this->emailMatches($order, $old['email'])) {
            return $this->render($response->withStatus(422), [
                'errors'       => [__('No subscription matches these details. Check the order number and the email address used for the order.')],
                'old'          => $old,
                'confirmation' => null,
            ]);
        }

        $alreadyCancelled = in_array((string) ($subscription['status'] ?? ''), ['cancelling', 'cancelled'], true);
        if (!$alreadyCancelled) {
            try {
                $this->subscriptions->cancelByGatewayId($gatewaySubId);
            } catch (\Throwable $e) {
                error_log('[Cancellation] Gateway cancellation failed for ' . $old['order_number'] . ': ' . $e->getMessage());

                // Never confirm a cancellation the payment provider did not
                // receive: the subscription would keep billing.
                return $this->render($response->withStatus(502), [
                    'errors'       => [__('The payment provider could not be reached, so the contract was not cancelled. Please try again in a few minutes or contact us.')],
                    'old'          => $old,
                    'confirmation' => null,
                ]);
            }
        }

        $subscription = $this->subscriptions->findByGatewayId($gatewaySubId) ?? $subscription;

        $confirmation = [
            'order_number' => (string) ($order['order_number'] ?? ''),
            'plan_name'    => (string) ($order['plan_name'] ?? ''),
            'email'        => (string) $old['email'],
            'confirmed_at' => date('Y-m-d H:i:s'),
            'status'       => (string) ($subscription['status'] ?? ''),
            'expires_at'   => (string) ($subscription['expires_at'] ?? ''),
            'already'      => $alreadyCancelled,
        ];

        if (!$alreadyCancelled) {
            $this->sendConfirmation($confirmation);
        }

        return $this->render($response, [
            'errors'       => [],
            'old'          => $old,
            'confirmation' => $confirmation,
        ]);
    }

    /**
     * @param array{order_number: string, email: string} $old
     * @return list<string>
     */
    private function validate(array $old): array
    {
        $errors = [];

        if ($old['order_number'] === '') {
            $errors[] = __('Enter the order number of the subscription you want to cancel.');
        }
        if ($old['email'] === '' || filter_var($old['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = __('Enter the email address you used for the subscription.');
        }

        return $errors;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSubscriptionOrder(string $orderNumber): ?array
    {
        $normalized = strtoupper(trim(ltrim(trim($orderNumber), '#')));
        $row        = $this->db->fetchAssociative(
            'SELECT * FROM ' . VL_DB_PREFIX . 'orders' . " WHERE order_number = ? AND order_type = 'subscription' ORDER BY id DESC LIMIT 1",
            [$normalized],
        );

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $order
     */
    private function emailMatches(array $order, string $email): bool
    {
        $billing = json_decode((string) ($order['billing'] ?? ''), true);
        $stored  = is_array($billing) ? trim((string) ($billing['email'] ?? '')) : '';

        return $stored !== '' && strcasecmp($stored, $email) === 0;
    }

    /**
     * @param array<string, mixed> $confirmation
     */
    private function sendConfirmation(array $confirmation): void
    {
        $locale = $this->translator->getLocale();

        try {
            $this->mail->sendTemplate(
                (string) $confirmation['email'],
                $this->translator->get('Cancellation confirmed — :reference', [':reference' => $confirmation['order_number']], $locale),
                'mail/cancellation-confirmation',
                $confirmation + ['site_url' => site_url('')],
                locale: $locale,
                recipientType: 'customer',
            );
        } catch (\Throwable $e) {
            error_log('[Cancellation] Confirmation mail failed for ' . $confirmation['order_number'] . ': ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(ResponseInterface $response, array $data): ResponseInterface
    {
        return $this->twig->render($response, 'cancellation/show.twig', $data + [
            'membership_url' => site_url((string) ($this->settings->get('routing_membership_prefix', '/membership') ?? '/membership')),
            'account_url'    => site_url((string) ($this->settings->get('routing_account_prefix', '/account') ?? '/account')),
        ]);
    }

    private function isEnabled(): bool
    {
        return ($this->settings->get('compliance_cancellation_function', '0') ?? '0') === '1'
            && ($this->settings->get('subscriptions_enabled', '1') ?? '1')            === '1';
    }
}
