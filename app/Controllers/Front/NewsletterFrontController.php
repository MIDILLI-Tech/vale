<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Front;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Newsletter\AutomationService;
use ValeApp\Application\Newsletter\ClickSignature;
use ValeApp\Domain\Membership\Repository\PlanRepositoryInterface;
use ValeApp\Domain\Newsletter\Entity\Subscriber;
use ValeApp\Domain\Newsletter\Repository\CampaignRepositoryInterface;
use ValeApp\Domain\Newsletter\Repository\SubscriberRepositoryInterface;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\Exception\DomainException;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Translation\Translator;

final class NewsletterFrontController
{
    use CaptchaTrait;

    public function __construct(
        private readonly Twig $twig,
        private readonly SubscriberRepositoryInterface $subscribers,
        private readonly CampaignRepositoryInterface $campaigns,
        private readonly MailService $mail,
        private readonly SessionManager $session,
        private readonly AutomationService $automationService,
        private readonly Translator $translator,
        private readonly DbalSettingsRepository $settings,
        private readonly PlanRepositoryInterface $plans,
        private readonly EventDispatcherInterface $events,
    ) {
    }

    public function subscribe(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body   = (array) $request->getParsedBody();
        $email  = is_string($body['email'] ?? null) ? trim($body['email']) : '';
        $isAjax = $request->getHeaderLine('X-Requested-With') === 'XMLHttpRequest';
        $tag    = is_string($body['tag'] ?? null) ? trim($body['tag']) : '';

        // The captcha type is rendered into the session when the form HTML is
        // generated. It is deliberately NOT read from the request body: a
        // visitor-supplied value would let bots downgrade or disable the check.
        // A request without any rendered form has no stored type, so it must
        // fail closed instead of silently skipping spam protection.
        $storedType  = $this->session->get('newsletter_captcha_type', '__missing__');
        $captchaType = is_string($storedType) ? strtolower(trim($storedType)) : '';
        if ($storedType === '__missing__' || $storedType === null || $captchaType === '') {
            $captchaType = 'math';
        } elseif (in_array($captchaType, ['none', 'off', '0'], true)) {
            $captchaType = 'disabled';
        }
        if ($captchaType !== 'disabled') {
            $captchaError = $this->validateNewsletterCaptcha($body, $captchaType);
            if ($captchaError !== null) {
                if ($isAjax) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'message' => $this->translator->get($captchaError),
                    ]));
                    return $response->withHeader('Content-Type', 'application/json');
                }
                $this->session->flash('error', $this->translator->get($captchaError));
                $referer = $request->getHeaderLine('Referer') ?: '/';
                return $response->withHeader('Location', $referer)->withStatus(302);
            }
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            if ($isAjax) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => $this->translator->get('Please enter a valid email address.')]));
                return $response->withHeader('Content-Type', 'application/json');
            }
            $this->session->flash('error', $this->translator->get('Please enter a valid email address.'));
            $referer = $request->getHeaderLine('Referer') ?: '/';
            return $response->withHeader('Location', $referer)->withStatus(302);
        }

        $existing = $this->subscribers->findByEmail($email);
        if ($existing !== null && $existing->isActive()) {
            if ($tag !== '') {
                $tags  = $existing->getTags();
                $added = [];
                foreach ($this->visitorTags($tag) as $singleTag) {
                    if (!in_array($singleTag, $tags, true)) {
                        $tags[]  = $singleTag;
                        $added[] = $singleTag;
                    }
                }
                if ($added !== []) {
                    $existing->setTags($tags);
                    $this->subscribers->save($existing);
                    foreach ($added as $addedTag) {
                        $this->automationService->enrollSubscriberByTag($existing, $addedTag);
                    }
                }
            }

            if ($isAjax) {
                $response->getBody()->write(json_encode(['success' => true, 'message' => $this->translator->get('You are already subscribed!')]));
                return $response->withHeader('Content-Type', 'application/json');
            }
            $this->session->flash('info', $this->translator->get('You are already subscribed!'));
            $referer = $request->getHeaderLine('Referer') ?: '/';
            return $response->withHeader('Location', $referer)->withStatus(302);
        }

        if ($existing === null) {
            $subscriber = new Subscriber(strtolower($email), bin2hex(random_bytes(16)));
        } else {
            // Resend confirmation
            $subscriber = $existing;
            // An unsubscribed address starts a new double opt-in.
            $subscriber->setStatus('pending');
        }

        if ($tag !== '') {
            $tags = $subscriber->getTags();
            foreach ($this->visitorTags($tag) as $singleTag) {
                if (!in_array($singleTag, $tags, true)) {
                    $tags[] = $singleTag;
                }
            }
            $subscriber->setTags($tags);
        }

        $this->subscribers->save($subscriber);
        if ($existing === null) {
            $this->events->doAction('subscriber.created', $subscriber);
        }

        // Send double opt-in confirmation email
        $confirmUrl = $this->getBaseUrl() . '/newsletter/confirm/' . $subscriber->getToken();
        $locale     = $this->translator->getLocale();
        try {
            $this->mail->sendTemplate(
                to: $email,
                subject: $this->translator->get('Confirm your subscription', [], $locale),
                template: 'mail/newsletter-confirmation',
                context: [
                    'confirm_url' => $confirmUrl,
                    'site_url'    => $this->getBaseUrl(),
                ],
                locale: $locale,
                recipientType: 'customer',
            );
        } catch (\Throwable $e) {
            // Subscriber row is already saved — never blow up into an error page
            // for a provider failure. The user can request the email again.
            error_log('[Newsletter] Confirmation email failed for ' . $email . ': ' . $e->getMessage());
            $mailFailed = true;
        }

        if (isset($mailFailed)) {
            if ($isAjax) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => $this->translator->get('Subscription saved, but the confirmation email could not be sent. Please try again later.')]));
                return $response->withHeader('Content-Type', 'application/json');
            }

            $this->session->flash('error', $this->translator->get('Subscription saved, but the confirmation email could not be sent. Please try again later.'));
            $referer = $request->getHeaderLine('Referer') ?: '/';
            return $response->withHeader('Location', $referer)->withStatus(302);
        }

        if ($isAjax) {
            $response->getBody()->write(json_encode(['success' => true, 'message' => $this->translator->get('Please check your email to confirm your subscription.')]));
            return $response->withHeader('Content-Type', 'application/json');
        }

        $this->session->flash('success', $this->translator->get('Please check your email to confirm your subscription.'));
        $referer = $request->getHeaderLine('Referer') ?: '/';
        return $response->withHeader('Location', $referer)->withStatus(302);
    }

    public function confirm(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $token      = preg_replace('/[^a-f0-9]/', '', $args['token'] ?? '');
        $subscriber = $token ? $this->subscribers->findByToken($token) : null;

        // An old confirmation link must not undo a later unsubscribe.
        if ($subscriber === null || $subscriber->getStatus() === 'unsubscribed') {
            return $this->twig->render($response->withStatus(404), 'newsletter/confirm.twig', [
                'success' => false,
                'message' => $this->translator->get('Invalid or expired confirmation link.'),
            ]);
        }

        if (!$subscriber->isActive()) {
            $subscriber->confirm();
            $this->subscribers->save($subscriber);
            $this->automationService->enrollSubscriber($subscriber);
        }

        return $this->twig->render($response, 'newsletter/confirm.twig', [
            'success' => true,
            'message' => $this->translator->get('Thank you! Your subscription is confirmed.'),
        ]);
    }

    public function unsubscribe(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $token      = preg_replace('/[^a-f0-9]/', '', $args['token'] ?? '');
        $subscriber = $token ? $this->subscribers->findByToken($token) : null;

        if ($subscriber !== null) {
            $subscriber->unsubscribe();
            $this->subscribers->save($subscriber);
        }

        // RFC 8058 one-click: Gmail POSTs here, expects 2xx, ignores the body.
        if ($request->getMethod() === 'POST') {
            $response->getBody()->write('Unsubscribed');
            return $response->withHeader('Content-Type', 'text/plain')->withStatus(200);
        }

        return $this->twig->render($response, 'newsletter/unsubscribe.twig', [
            'success' => $subscriber !== null,
        ]);
    }

    public function trackOpen(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $token = preg_replace('/[^a-f0-9]/', '', $args['token'] ?? '');
        if ($token !== '') {
            $path = $request->getUri()->getPath();
            if (str_contains($path, '/open-auto/')) {
                $this->automationService->recordOpen($token);
            } else {
                $this->campaigns->recordOpen($token);
            }
        }

        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $response->getBody()->write($gif);
        return $response
            ->withHeader('Content-Type', 'image/gif')
            ->withHeader('Cache-Control', 'no-store, no-cache')
            ->withStatus(200);
    }

    public function trackClick(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $token = preg_replace('/[^a-f0-9]/', '', $args['token'] ?? '');
        $query = $request->getQueryParams();
        $url   = is_string($query['url'] ?? null) ? $query['url'] : '';
        $sig   = is_string($query['s'] ?? null) ? $query['s'] : '';

        // Links from emails sent before signing existed are accepted as long as
        // their tracking token is real; anything else would be an open redirect.
        $isAutomation = str_contains($request->getUri()->getPath(), '/click-auto/');
        $allowed      = ClickSignature::isValid($url, $sig);
        if (!$allowed && $token !== '') {
            $allowed = $isAutomation
                ? !$this->automationService->isUnknownTrackingToken($token)
                : !$this->campaigns->isUnknownTrackingToken($token);
        }

        if ($token !== '') {
            if ($isAutomation) {
                $this->automationService->recordClick($token);
            } else {
                $this->campaigns->recordClick($token);
            }
        }

        $url = $allowed ? str_replace(["\r", "\n", "\0"], '', $url) : '';

        $isHttp = str_starts_with($url, 'http://') || str_starts_with($url, 'https://');
        if ($url === '' || !$isHttp) {
            return $response->withStatus(302)->withHeader('Location', '/');
        }

        return $response->withStatus(302)->withHeader('Location', $url);
    }

    /**
     * Tags sent along with the public form. Plan tags unlock paid content and
     * the order tags drive shop automations, so a visitor cannot assign them.
     *
     * @return string[]
     */
    private function visitorTags(string $raw): array
    {
        $reserved = ['customer', 'pending_order'];
        foreach ($this->plans->findAll() as $plan) {
            // Both fields hold comma-separated lists.
            array_push($reserved, ...explode(',', $plan->getTag() . ',' . $plan->getTrialTag()));
        }
        $reserved = array_map(static fn (string $tag): string => mb_strtolower(trim($tag)), $reserved);

        $tags = [];
        foreach (explode(',', $raw) as $tag) {
            $tag = mb_substr(trim($tag), 0, 100);
            if ($tag !== '' && !in_array(mb_strtolower($tag), $reserved, true)) {
                $tags[] = $tag;
            }
        }

        return array_slice(array_values(array_unique($tags)), 0, 20);
    }

    private function validateNewsletterCaptcha(array $body, string $type): ?string
    {
        $honeypotField = (string) $this->session->get('newsletter_honeypot_name', '_hp_name');
        if ($honeypotField === '') {
            $honeypotField = '_hp_name';
        }

        return $this->validateCaptchaValue($body, $type, 'newsletter_captcha_answer', $honeypotField);
    }

    private function getBaseUrl(): string
    {
        return __require_app_url();
    }
}
