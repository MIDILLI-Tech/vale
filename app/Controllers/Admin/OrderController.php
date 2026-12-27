<?php

declare(strict_types=1);

namespace ValeApp\App\Controllers\Admin;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use ValeApp\Application\Mail\MailService;
use ValeApp\Application\Membership\SubscriptionService;
use ValeApp\Application\Shop\BankTransferDetailsService;
use ValeApp\Application\Shop\ChangeOrderStatusUseCase;
use ValeApp\Application\Shop\EInvoice\En16931Invoice;
use ValeApp\Application\Shop\InvoiceVatBreakdown;
use ValeApp\Application\Shop\OrderShippingEstimator;
use ValeApp\Application\Shop\OrderStatusEffects;
use ValeApp\Application\Shop\UpdateOrderTrackingUseCase;
use ValeApp\Application\Shop\VariationPrice;
use ValeApp\Application\Shop\WithdrawalService;
use ValeApp\Application\Webhook\OutboundWebhookService;
use ValeApp\Domain\Shared\Event\EventDispatcherInterface;
use ValeApp\Domain\Shared\ValueObject\Pagination;
use ValeApp\Domain\Shop\Entity\Coupon;
use ValeApp\Domain\Shop\Entity\Invoice;
use ValeApp\Domain\Shop\Entity\Order;
use ValeApp\Domain\Shop\Entity\OrderLog;
use ValeApp\Domain\Shop\Entity\Product;
use ValeApp\Domain\Shop\OrderStatus;
use ValeApp\Domain\Shop\Port\OrderPaymentClaimInterface;
use ValeApp\Domain\Shop\Repository\CountryTaxRateRepositoryInterface;
use ValeApp\Domain\Shop\Repository\CouponRepositoryInterface;
use ValeApp\Domain\Shop\Repository\DownloadRepositoryInterface;
use ValeApp\Domain\Shop\Repository\InvoiceRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderLogRepositoryInterface;
use ValeApp\Domain\Shop\Repository\OrderRepositoryInterface;
use ValeApp\Domain\Shop\Repository\ProductRepositoryInterface;
use ValeApp\Domain\Shop\Repository\WithdrawalRequestRepositoryInterface;
use ValeApp\Infrastructure\Cache\AdminSearchCache;
use ValeApp\Infrastructure\EInvoice\UblInvoiceXmlBuilder;
use ValeApp\Infrastructure\EInvoice\ZugferdPdfBuilder;
use ValeApp\Infrastructure\Payment\CheckoutComGateway;
use ValeApp\Infrastructure\Payment\MollieGateway;
use ValeApp\Infrastructure\Payment\PayPalGateway;
use ValeApp\Infrastructure\Payment\StripeGateway;
use ValeApp\Infrastructure\Payment\TwoCheckoutGateway;
use ValeApp\Infrastructure\Pdf\PdfGeneratorInterface;
use ValeApp\Infrastructure\Persistence\DbalSettingsRepository;
use ValeApp\Infrastructure\Session\SessionManager;
use ValeApp\Infrastructure\Shop\ShippingCarrierCatalog;
use ValeApp\Infrastructure\Translation\Translator;

final class OrderController
{
    // The note is stored translated, so only its shape is stable: the refund ID ends it.
    private const REFUND_ID_PATTERN = '/:\s*([A-Za-z0-9_\-]+)\.?\s*$/';

    public function __construct(
        private readonly Translator $translator,
        private readonly Twig $twig,
        private readonly OrderRepositoryInterface $orders,
        private readonly SessionManager $session,
        private readonly ProductRepositoryInterface $products,
        private readonly CouponRepositoryInterface $coupons,
        private readonly OrderLogRepositoryInterface $orderLogs,
        private readonly DbalSettingsRepository $settings,
        private readonly CountryTaxRateRepositoryInterface $countryTaxRates,
        private readonly EventDispatcherInterface $events,
        private readonly OutboundWebhookService $webhookService,
        private readonly OrderStatusEffects $orderStatusEffects,
        private readonly ChangeOrderStatusUseCase $changeOrderStatus,
        private readonly UpdateOrderTrackingUseCase $updateOrderTracking,
        private readonly OrderShippingEstimator $orderEstimator,
        private readonly ShippingCarrierCatalog $carrierCatalog,
        private readonly ?MailService $mail = null,
        private readonly ?DownloadRepositoryInterface $downloadRepo = null,
        private readonly ?PdfGeneratorInterface $pdfGenerator = null,
        private readonly ?PayPalGateway $paypalGateway = null,
        private readonly ?StripeGateway $stripeGateway = null,
        private readonly ?MollieGateway $mollieGateway = null,
        private readonly ?TwoCheckoutGateway $twoCheckoutGateway = null,
        private readonly ?CheckoutComGateway $checkoutComGateway = null,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly ?BankTransferDetailsService $bankTransferDetails = null,
        private readonly ?AdminSearchCache $searchCache = null,
        private readonly ?WithdrawalRequestRepositoryInterface $withdrawals = null,
        private readonly ?InvoiceRepositoryInterface $invoices = null,
        private readonly ?UblInvoiceXmlBuilder $ublBuilder = null,
        private readonly ?ZugferdPdfBuilder $zugferdBuilder = null,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        $params  = $request->getQueryParams();
        $filters = [];
        if (!empty($params['status'])) {
            $filters['status'] = $params['status'];
        }
        if (!empty($params['from'])) {
            $filters['from'] = $params['from'];
        }
        if (!empty($params['to'])) {
            $filters['to'] = $params['to'];
        }
        if (!empty($params['coupon_code'])) {
            $filters['coupon_code'] = strtoupper(trim($params['coupon_code']));
        }
        if (!empty($params['product_id'])) {
            $filters['product_id'] = (int) $params['product_id'];
        }
        if (isset($params['business']) && $params['business'] !== '') {
            $filters['business'] = $params['business'] === '1';
        }
        if (!empty($params['withdrawal'])) {
            $filters['withdrawal'] = true;
        }

        $baseCount  = $this->orders->count($filters);
        $clientSide = $baseCount <= client_side_search_fetch_limit() && empty($params['search']);

        if ($clientSide) {
            $pagination = new Pagination(1, 100000);
            $orders     = $this->orders->findAll($pagination, $filters);
            $total      = !empty($filters['search']) ? $this->orders->count($filters) : $baseCount;
        } else {
            if (!empty($params['search'])) {
                $filters['search'] = $params['search'];
            }
            $page       = max(1, (int) ($params['page'] ?? 1));
            $perPage    = max(1, min(100, (int) ($params['per_page'] ?? 20)));
            $pagination = new Pagination($page, $perPage, $params['sort'] ?? null, $params['dir'] ?? 'desc');

            $orderKey = $this->orderSearchKeyParts($filters, $pagination);
            $cached   = $orderKey !== null
                ? $this->searchCache->getObjects('order_search', $orderKey, [Order::class])
                : null;
            $orders = $cached !== null ? $cached['items'] : null;

            if ($orders === null) {
                $total  = $this->orders->count($filters);
                $orders = $this->orders->findAll($pagination, $filters);
                if ($orderKey !== null) {
                    $this->searchCache->setObjects('order_search', $orderKey, $total, $orders, 120);
                }
            } else {
                $total = $cached['total'];
            }
        }

        $orderWithdrawals = $this->withdrawals?->summariesForOrders(
            array_map(static fn (Order $order): int => (int) $order->getId(), $orders),
        ) ?? [];

        $b2bEnabled         = in_array((string) ($this->settings->get('shop_customer_type', 'both') ?? 'both'), ['both', 'b2b'], true);
        $showBusinessFilter = $b2bEnabled && $this->orders->count(['business' => true]) > 0;

        $carry             = array_diff_key($params, array_flip(['page', 'sort', 'dir', 'search', 'per_page']));
        $filterProductName = null;
        if (!empty($filters['product_id'])) {
            $product = $this->products->findById($filters['product_id']);
            if ($product !== null) {
                $filterProductName = $product->getName();
            }
        }
        $baseUrl = admin_url('/orders') . ($carry ? '?' . http_build_query($carry) : '');

        $carryWithoutProduct = $carry;
        unset($carryWithoutProduct['product_id']);
        $removeProductUrl = admin_url('/orders') . ($carryWithoutProduct ? '?' . http_build_query($carryWithoutProduct) : '');

        $carryWithoutCoupon = $carry;
        unset($carryWithoutCoupon['coupon_code']);
        $removeCouponUrl = admin_url('/orders') . ($carryWithoutCoupon ? '?' . http_build_query($carryWithoutCoupon) : '');

        return $this->twig->render($response, 'admin/orders/index.twig', [
            'orders'               => $orders,
            'total'                => $total,
            'filters'              => $params,
            'client_side'          => $clientSide,
            'page'                 => $clientSide ? 1 : $pagination->page,
            'per_page'             => $clientSide ? 20 : $pagination->perPage,
            'base_url'             => $baseUrl,
            'filterProductName'    => $filterProductName,
            'removeProductUrl'     => $removeProductUrl,
            'removeCouponUrl'      => $removeCouponUrl,
            'show_business_filter' => $showBusinessFilter,
            'order_withdrawals'    => $orderWithdrawals,
        ]);
    }

    public function reports(Request $request, Response $response): Response
    {
        [$from, $to] = $this->reportPeriod($request);

        $data = $this->orders->getReportData($from, $to);

        return $this->twig->render($response, 'admin/orders/reports.twig', [
            'from'                  => $from,
            'to'                    => $to,
            'data'                  => $data,
            'payment_method_labels' => $this->availablePaymentMethods(),
        ]);
    }

    public function reportsPdf(Request $request, Response $response): Response
    {
        [$from, $to] = $this->reportPeriod($request);

        $data = $this->orders->getReportData($from, $to);

        $html = $this->twig->fetch('admin/orders/report-pdf.twig', [
            'from'                  => $from,
            'to'                    => $to,
            'data'                  => $data,
            'shop'                  => $this->getShopData(),
            'payment_method_labels' => $this->availablePaymentMethods(),
        ]);

        if ($this->pdfGenerator === null || !$this->pdfGenerator->isAvailable()) {
            $this->session->set('flash_error', $this->translator->get('PDF generation is not available.'));
            return $response->withHeader('Location', admin_url('/orders/reports?from=' . $from . '&to=' . $to))->withStatus(302);
        }

        $pdf = $this->pdfGenerator->generate($html);

        $this->session->set('flash_success', $this->translator->get('Report exported.'));
        $response->getBody()->write($pdf);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="report-' . $from . '-to-' . $to . '.pdf"');
    }

    /** @return array{0: string, 1: string} */
    private function reportPeriod(Request $request): array
    {
        $params = $request->getQueryParams();
        $now    = new \DateTimeImmutable();

        return [
            self::isIsoDate($params['from'] ?? null) ? $params['from'] : $now->modify('-30 days')->format('Y-m-d'),
            self::isIsoDate($params['to'] ?? null) ? $params['to'] : $now->format('Y-m-d'),
        ];
    }

    private static function isIsoDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function getShopData(): array
    {
        return [
            'company_name' => (string) ($this->settings->get('shop_company_name', '') ?? ''),
            'address_1'    => (string) ($this->settings->get('shop_address_1', '') ?? ''),
            'address_2'    => (string) ($this->settings->get('shop_address_2', '') ?? ''),
            'city'         => (string) ($this->settings->get('shop_city', '') ?? ''),
            'state'        => (string) ($this->settings->get('shop_state', '') ?? ''),
            'postcode'     => (string) ($this->settings->get('shop_postcode', '') ?? ''),
            'country'      => (string) ($this->settings->get('shop_country', '') ?? ''),
            'phone'        => (string) ($this->settings->get('shop_phone', '') ?? ''),
            'email'        => (string) ($this->settings->get('shop_email', '') ?? ''),
            'vat_number'   => (string) ($this->settings->get('shop_vat_number', '') ?? ''),
            'tax_number'   => (string) ($this->settings->get('shop_tax_number', '') ?? ''),
        ];
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $logs    = $this->orderLogs->findByOrderId($order->getId());
        $refData = require dirname(__DIR__, 3) . '/config/reference-data.php';

        $isBankTransfer = BankTransferDetailsService::isBankTransferMethod($order->getPaymentMethod());

        $withdrawalDays     = max(1, (int) ($this->settings->get('refund_period_days', '14') ?? 14));
        $withdrawalStart    = $order->getDeliveredAt() ?? $order->getPaidAt() ?? $order->getCreatedAt();
        $withdrawalDeadline = $withdrawalStart !== null ? WithdrawalService::periodEnd($withdrawalStart, $withdrawalDays) : null;

        $invoiceVersions = $this->extractAllInvoiceVersions($logs);
        $versionMap      = [];
        foreach ($invoiceVersions as $version) {
            $versionMap[$version['log_id']] = $version;
        }

        return $this->twig->render($response, 'admin/orders/show.twig', [
            'order'                         => $order,
            'logs'                          => $logs,
            'refund_id'                     => $this->extractRefundIdFromLogs($logs),
            'invoice_snapshot'              => $this->extractInvoiceSnapshotFromLogs($logs),
            'invoice_versions'              => $invoiceVersions,
            'einvoicing_enabled'            => $this->einvoicingEnabled(),
            'withdrawal_deadline'           => $withdrawalDeadline,
            'withdrawal_deadline_estimated' => !$order->hasConfirmedDelivery(),
            'withdrawal_days'               => $withdrawalDays,
            'order_withdrawals'             => $this->withdrawals?->findAll(new Pagination(1, 20), ['order_id' => (int) $order->getId()]) ?? [],
            'invoice_version_map'           => $versionMap,
            'status_labels'                 => OrderStatus::STATUSES,
            'payment_methods'               => $this->availablePaymentMethods(),
            'country_codes'                 => $refData['country_codes']     ?? [],
            'shipping_carriers'             => $this->carrierCatalog->all(),
            'payment_link'                  => $this->session->flash('payment_link'),
            'downloads'                     => $this->downloadRepo?->findGrantsByOrderId($order->getId()) ?? [],
            'is_bank_transfer'              => $isBankTransfer,
            'bank_details'                  => $isBankTransfer && $this->bankTransferDetails !== null
                ? $this->bankTransferDetails->forOrder($order)
                : null,
        ]);
    }

    /** POST /admin/orders/{id}/billing */
    public function updateBilling(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $body    = (array) $request->getParsedBody();
        $billing = $order->getBilling();

        $updated = [
            'first_name' => trim((string) ($body['first_name'] ?? '')),
            'last_name'  => trim((string) ($body['last_name'] ?? '')),
            'email'      => strtolower(trim((string) ($body['email'] ?? ''))),
            'phone'      => trim((string) ($body['phone'] ?? '')),
            'address'    => trim((string) ($body['address'] ?? '')),
            'address_1'  => trim((string) ($body['address_1'] ?? '')),
            'address_2'  => trim((string) ($body['address_2'] ?? '')),
            'city'       => trim((string) ($body['city'] ?? '')),
            'state'      => trim((string) ($body['state'] ?? '')),
            'postcode'   => trim((string) ($body['postcode'] ?? '')),
            'country'    => strtoupper(trim((string) ($body['country'] ?? ''))),
        ];

        if ($updated['first_name'] === '' || $updated['email'] === '') {
            $this->session->flash('error', $this->translator->get('Billing first name and email are required.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        if (!filter_var($updated['email'], FILTER_VALIDATE_EMAIL)) {
            $this->session->flash('error', $this->translator->get('Billing email format is invalid.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        // Preserve existing custom/checkout metadata inside billing payload.
        foreach ($billing as $key => $value) {
            if (!array_key_exists($key, $updated)) {
                $updated[$key] = $value;
            }
        }

        $order->setBilling($updated);
        $this->orders->save($order);

        $this->orderLogs->add(
            $order->getId(),
            'billing_updated',
            $this->translator->get('Billing details updated by admin.'),
            'system',
            (int) $this->session->get('user_id'),
            (string) ($this->session->get('user_name') ?? 'Admin'),
        );

        $this->session->flash('success', $this->translator->get('Billing details updated.'));
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    public function updateShipping(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $body    = (array) $request->getParsedBody();
        $current = $order->getShippingAddress();

        $updated = [
            'first_name' => trim((string) ($body['shipping_first_name'] ?? '')),
            'last_name'  => trim((string) ($body['shipping_last_name'] ?? '')),
            'company'    => trim((string) ($body['shipping_company'] ?? '')),
            'address_1'  => trim((string) ($body['shipping_address_1'] ?? '')),
            'address_2'  => trim((string) ($body['shipping_address_2'] ?? '')),
            'city'       => trim((string) ($body['shipping_city'] ?? '')),
            'state'      => trim((string) ($body['shipping_state'] ?? '')),
            'postcode'   => trim((string) ($body['shipping_postcode'] ?? '')),
            'country'    => strtoupper(trim((string) ($body['shipping_country'] ?? ''))),
            'phone'      => trim((string) ($body['shipping_phone'] ?? '')),
        ];

        if (!empty(array_filter($updated))) {
            $order->setShippingAddress($updated);
        } else {
            $order->setShippingAddress([]);
        }

        $this->orders->save($order);

        $this->orderLogs->add(
            $order->getId(),
            'shipping_updated',
            $this->translator->get('Shipping details updated by admin.'),
            'system',
            (int) $this->session->get('user_id'),
            (string) ($this->session->get('user_name') ?? 'Admin'),
        );

        $this->session->flash('success', $this->translator->get('Shipping details updated.'));
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    public function updateStatus(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $body   = (array) $request->getParsedBody();
        $status = (string) ($body['status'] ?? '');

        if (OrderStatus::isValid($status) && $status !== $order->getStatus()) {
            $this->changeOrderStatus->execute($order, $status);
            $this->searchCache?->bump('order_search');
            $this->session->flash('success', $this->translator->get('Order status updated.'));
        }

        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /** POST /admin/orders/{id}/payment-method */
    public function updatePaymentMethod(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $body    = (array) $request->getParsedBody();
        $method  = trim((string) ($body['payment_method'] ?? ''));
        $allowed = array_keys($this->availablePaymentMethods());
        $old     = (string) ($order->getPaymentMethod() ?? '');

        if (!in_array($method, $allowed, true)) {
            $this->session->flash('error', $this->translator->get('Invalid payment method.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        if ($method !== $old) {
            $order->setPaymentMethod($method);
            $this->orders->save($order);

            $oldLabel = $old !== '' ? ucfirst(str_replace('_', ' ', $old)) : '—';
            $newLabel = ucfirst(str_replace('_', ' ', $method));
            $this->orderLogs->add(
                $order->getId(),
                'payment_method_changed',
                $this->translator->get(
                    'Payment method changed from ":from" to ":to".',
                    [':from' => $oldLabel, ':to' => $newLabel]
                )
            );

            $this->session->flash('success', $this->translator->get('Payment method updated.'));
        }

        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /** POST /admin/orders/{id}/refund/approve */
    public function approveRefundRequest(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        if ($order->getStatus() !== 'refund_requested') {
            $this->session->flash('error', $this->translator->get('Order has no pending refund request.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $body            = (array) $request->getParsedBody();
        $adminNote       = trim((string) ($body['admin_note'] ?? ''));
        $refundAmountRaw = trim((string) ($body['refund_amount'] ?? ''));
        $refundAmount    = (float) str_replace(',', '.', $refundAmountRaw === '' ? '0' : $refundAmountRaw);

        if ($refundAmount <= 0.0) {
            $this->session->flash('error', $this->translator->get('Please enter a valid refund amount.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }
        if ($refundAmount > (float) $order->getTotal()) {
            $this->session->flash('error', $this->translator->get('Refund amount cannot exceed order total.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $paymentMethod = (string) ($order->getPaymentMethod() ?? '');
        $viaGateway    = in_array($paymentMethod, $this->registeredGatewayNames(), true);
        $newStatus     = $viaGateway ? 'refunded' : 'cancelled';

        // Two clicks at the same time must not send two partial refunds.
        if (!$this->claimRefundRequest($order, $newStatus)) {
            $this->session->flash('error', $this->translator->get('Order has no pending refund request.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        if ($viaGateway) {
            try {
                $refundResult = $this->performGatewayRefund($order, $refundAmount, $adminNote);
                $refundId     = trim((string) ($refundResult['refund_id'] ?? ''));
                if ($refundId !== '') {
                    $this->orderLogs->add(
                        $order->getId(),
                        'payment_refunded',
                        $this->translator->get(
                            ':gateway refund completed. Amount: :amount :currency. Refund ID: :refund_id.',
                            [
                                ':gateway'   => ucfirst($paymentMethod),
                                ':amount'    => number_format($refundAmount, 2, '.', ''),
                                ':currency'  => $order->getCurrency(),
                                ':refund_id' => $refundId,
                            ]
                        ),
                        'system',
                        (int) $this->session->get('user_id'),
                        (string) ($this->session->get('user_name') ?? 'Admin'),
                    );
                }
            } catch (\Throwable $e) {
                if ($this->orders instanceof OrderPaymentClaimInterface) {
                    $this->orders->claimStatus((int) $order->getId(), $newStatus, 'refund_requested');
                }
                $this->session->flash('error', $this->translator->get(':gateway refund failed: :message', [':gateway' => ucfirst($paymentMethod), ':message' => htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')]));
                return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
            }
        }

        $wasPaid   = $order->getPaidAt() !== null;
        $oldStatus = $order->getStatus();

        $order->setStatus($newStatus);
        $this->orders->save($order);
        $this->searchCache?->bump('order_search');

        if ($wasPaid) {
            $this->events->doAction('order.reversed', $order);
        }

        $this->orderStatusEffects->syncDownloadRevocation($order, $newStatus);
        $this->orderStatusEffects->syncCouponUsage($order, $oldStatus, $newStatus);
        if (OrderStatus::isReversal($newStatus)) {
            $this->orderStatusEffects->tagSubscriberReversed($order);
        }

        if ($order->getOrderType() === 'subscription' && $this->subscriptionService !== null) {
            $subscriptionId = $order->getSubscriptionId();
            if ($subscriptionId !== null && $subscriptionId !== '') {
                $gateway = $order->getPaymentMethod();
                try {
                    if ($gateway === 'stripe' && $this->stripeGateway !== null) {
                        $this->stripeGateway->cancelSubscription($subscriptionId);
                    } elseif ($gateway === 'paypal' && $this->paypalGateway !== null) {
                        $this->paypalGateway->cancelBillingAgreement($subscriptionId);
                    }
                } catch (\Throwable $e) {
                    error_log('Failed to cancel subscription at gateway: ' . $e->getMessage());
                }

                $this->subscriptionService->updateSubscriptionStatus($subscriptionId, 'cancelled');
                $this->subscriptionService->removePlanTagBySubscriptionId($subscriptionId);
            }
        }

        $note = $this->translator->get('Refund request approved by admin.');
        $note .= ' Amount: ' . number_format($refundAmount, 2, '.', '') . ' ' . $order->getCurrency() . '.';
        if ($adminNote !== '') {
            $note .= ' Note: ' . $adminNote;
        }
        $this->orderLogs->add($order->getId(), 'refund_request_approved', $note, 'system', (int) $this->session->get('user_id'), (string) ($this->session->get('user_name') ?? 'Admin'));

        $this->events?->doAction('order.status_changed', $order, $newStatus);
        $this->sendRefundReviewEmail($order, true, $adminNote);
        if ($newStatus === 'refunded') {
            $this->session->flash('success', $this->translator->get('Refund request approved and gateway refund completed.'));
        } else {
            $this->session->flash('success', $this->translator->get('Refund request approved and order cancelled.'));
        }

        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    private function claimRefundRequest(Order $order, string $newStatus): bool
    {
        return !$this->orders instanceof OrderPaymentClaimInterface
            || $this->orders->claimStatus((int) $order->getId(), 'refund_requested', $newStatus);
    }

    /** POST /admin/orders/{id}/refund/reject */
    public function rejectRefundRequest(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        if ($order->getStatus() !== 'refund_requested') {
            $this->session->flash('error', $this->translator->get('Order has no pending refund request.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $body   = (array) $request->getParsedBody();
        $reason = trim((string) ($body['reject_reason'] ?? ''));
        if ($reason === '') {
            $this->session->flash('error', $this->translator->get('Please provide a rejection reason.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        if (!$this->claimRefundRequest($order, 'refund_rejected')) {
            $this->session->flash('error', $this->translator->get('Order has no pending refund request.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $order->setStatus('refund_rejected');
        $this->orders->save($order);
        $this->searchCache?->bump('order_search');

        $this->orderLogs->add(
            $order->getId(),
            'refund_request_rejected',
            $this->translator->get('Reason: :reason', [':reason' => $reason]),
            'system',
            (int) $this->session->get('user_id'),
            (string) ($this->session->get('user_name') ?? 'Admin'),
        );

        $this->events?->doAction('order.status_changed', $order, 'refund_rejected');
        $this->sendRefundReviewEmail($order, false, $reason);
        $this->session->flash('success', $this->translator->get('Refund request rejected and customer notified.'));

        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    public function couponPreview(Request $request, Response $response): Response
    {
        $body     = (array) $request->getParsedBody();
        $code     = strtoupper(trim($body['code'] ?? ''));
        $subtotal = max(0.0, (float) str_replace(',', '.', $body['subtotal'] ?? '0'));

        $payload = ['valid' => false, 'discount' => 0.0, 'free_shipping' => false];

        if ($code !== '') {
            $lines  = $this->couponPreviewLines(is_array($body['items'] ?? null) ? $body['items'] : []);
            $email  = is_string($body['email'] ?? null) ? $body['email'] : '';
            $coupon = $this->applicableCoupon($code, $subtotal, $lines, $email);
            if ($coupon !== null) {
                $payload['valid']         = true;
                $payload['discount']      = round($coupon->calculateDiscountForLines($lines), 2);
                $payload['free_shipping'] = $coupon->hasFreeShipping();
            }
        }

        $response->getBody()->write(json_encode($payload));

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * The coupon, if a manual order with these lines and this customer may use it.
     *
     * @param array<int, array{price: float, qty: int, product_id: int, category_ids: int[], variation_id: int}> $lines
     */
    private function applicableCoupon(string $code, float $subtotal, array $lines, string $email): ?Coupon
    {
        $coupon = $this->coupons->findByCode($code);
        if ($coupon === null
            || $coupon->getTargetType() !== 'product'
            || !$coupon->isValid($subtotal)
            || $coupon->eligibleLines($lines) === []
        ) {
            return null;
        }

        $email   = strtolower(trim($email));
        $allowed = $coupon->getAllowedEmails();
        if ($allowed !== [] && !in_array($email, $allowed, true)) {
            return null;
        }

        $maxPerEmail = $coupon->getMaxUsesPerEmail();
        if ($maxPerEmail > 0 && $email !== '' && $this->coupons->countUsesByEmail($coupon->getCode(), $email) >= $maxPerEmail) {
            return null;
        }

        return $coupon;
    }

    /**
     * @param array<mixed> $rows
     * @return list<array{price: float, qty: int, product_id: int, category_ids: int[], variation_id: int}>
     */
    private function couponPreviewLines(array $rows): array
    {
        $lines = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productId = (int) ($row['product_id'] ?? 0);
            $product   = $productId > 0 ? $this->products->findById($productId) : null;
            $lines[]   = [
                'price'        => (float) str_replace(',', '.', (string) ($row['price'] ?? '0')),
                'qty'          => max(1, (int) ($row['qty'] ?? 1)),
                'product_id'   => $product !== null ? $productId : 0,
                'category_ids' => $product !== null ? array_map('intval', $product->getCategoryIds()) : [],
                'variation_id' => (int) ($row['variation_id'] ?? 0),
            ];
        }

        return $lines;
    }

    /** @return array<string,string> payment method slug => label (offline + enabled gateways) */
    private function availablePaymentMethods(): array
    {
        $methods = [
            'cash'          => $this->translator->get('Cash'),
            'manual'        => $this->translator->get('Manual / Other'),
            // Must match the checkout-side slug ("banktransfer") so payment-method
            // checks treat admin-created and customer-created orders identically.
            'banktransfer' => $this->translator->get('Bank Transfer'),
        ];

        $refData  = require dirname(__DIR__, 3) . '/config/reference-data.php';
        $gateways = $refData['signup_urls']['payment_gateways'] ?? [];
        foreach ($gateways as $slug => $gateway) {
            if ($this->settings->get($slug . '_enabled', '0') === '1') {
                $methods[$slug] = $gateway['name'] ?? ucfirst($slug);
            }
        }

        return $methods;
    }

    public function create(Request $request, Response $response): Response
    {
        $referenceData   = require dirname(__DIR__, 3) . '/config/reference-data.php';
        $currencyCatalog = is_array($referenceData['currencies'] ?? null) ? $referenceData['currencies'] : [];
        $countryCodes    = is_array($referenceData['country_codes'] ?? null) ? $referenceData['country_codes'] : [];
        $defaultCurrency = $this->settings->get('currency', 'USD');

        $paymentMethods = $this->availablePaymentMethods();

        return $this->twig->render($response, 'admin/orders/create.twig', [
            'payment_methods'  => $paymentMethods,
            'statuses'         => OrderStatus::STATUSES,
            'currency_catalog' => $currencyCatalog,
            'country_codes'    => $countryCodes,
            'default_currency' => $defaultCurrency,
            'flash_error'      => $this->session->flash('flash_error'),
        ]);
    }

    public function store(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();

        // --- Billing ---
        $billing = [
            'first_name' => trim($body['first_name'] ?? ''),
            'last_name'  => trim($body['last_name']  ?? ''),
            'email'      => trim($body['email']      ?? ''),
            'phone'      => trim($body['phone']      ?? ''),
            'address_1'  => trim($body['address_1']  ?? ''),
            'address_2'  => trim($body['address_2']  ?? ''),
            'city'       => trim($body['city']       ?? ''),
            'state'      => trim($body['state']      ?? ''),
            'postcode'   => trim($body['postcode']   ?? ''),
            'country'    => trim($body['country']    ?? ''),
        ];

        if (empty($billing['first_name']) || empty($billing['email'])) {
            $this->session->flash('error', $this->translator->get('First name and email are required.'));
            return $response->withHeader('Location', admin_url('/orders/create'))->withStatus(302);
        }
        if (filter_var($billing['email'], FILTER_VALIDATE_EMAIL) === false) {
            $this->session->flash('error', $this->translator->get('Billing email format is invalid.'));
            return $response->withHeader('Location', admin_url('/orders/create'))->withStatus(302);
        }

        $taxPolicy = $this->resolveTaxPolicyForCountry(strtoupper($billing['country']));

        // --- Line items ---
        $rawItems    = $body['items'] ?? [];
        $items       = [];
        $couponLines = [];
        $subtotal    = 0.0;

        foreach ((array) $rawItems as $row) {
            $qty   = max(1, (int) ($row['qty'] ?? 1));
            $price = (float) str_replace(',', '.', $row['price'] ?? '0');
            $name  = trim($row['name'] ?? '');
            $pid   = isset($row['product_id']) && (int) $row['product_id'] > 0
                ? (int) $row['product_id'] : null;
            $vid   = isset($row['variation_id']) && (int) $row['variation_id'] > 0
                ? (int) $row['variation_id'] : null;

            $sku           = null;
            $variationData = null;
            $product       = null;
            $variationRow  = null;

            // If a product was selected, use its name/price unless overridden
            if ($pid !== null) {
                $product = $this->products->findById($pid);
                if ($product !== null) {
                    if (empty($name)) {
                        $name = $product->getName();
                    }

                    if ($vid !== null) {
                        foreach ($this->products->findVariationsByProductId($pid) as $v) {
                            if ((int) $v['id'] === $vid) {
                                $variationRow = $v;
                                break;
                            }
                        }
                    }

                    if ($variationRow !== null) {
                        $attrs = is_string($variationRow['attributes'] ?? null)
                            ? json_decode((string) $variationRow['attributes'], true)
                            : ($variationRow['attributes'] ?? null);
                        if (is_array($attrs)) {
                            foreach ((array) ($row['variation_selected'] ?? []) as $tKey => $tVal) {
                                $tKey = trim((string) $tKey);
                                $tVal = trim((string) $tVal);
                                if ($tKey !== '' && $tVal !== '') {
                                    $attrs[$tKey] = $tVal;
                                }
                            }
                            if ($attrs !== []) {
                                $variationData = json_encode($attrs);
                            }
                        }
                        $variationSku = trim((string) ($variationRow['sku'] ?? ''));
                        $sku          = $variationSku !== '' ? $variationSku : ($product->getSku() ?? null);
                        if ($price <= 0.0) {
                            $price = VariationPrice::resolve($variationRow);
                        }
                    } else {
                        $vid = null;
                        if ($price <= 0.0) {
                            $price = $product->getPrice();
                        }
                    }
                } else {
                    $pid = null;
                    $vid = null;
                }
            }

            if (empty($name) || $price < 0) {
                continue;
            }

            $lineSubtotal = round($price * $qty, 2);
            $subtotal    += $lineSubtotal;
            $couponLines[] = [
                'price'        => $price,
                'qty'          => $qty,
                'product_id'   => (int) ($pid ?? 0),
                'category_ids' => $product !== null ? array_map('intval', $product->getCategoryIds()) : [],
                'variation_id' => (int) ($vid ?? 0),
            ];
            $items[] = [
                'product_id'     => $pid,
                'variation_id'   => $vid,
                'name'           => $name,
                'sku'            => $sku,
                'qty'            => $qty,
                'price'          => $price,
                'subtotal'       => $lineSubtotal,
                'variation_data' => $variationData,
                'tax_rate'       => $this->manualLineVatRate($product, $variationRow, $billing['country'], $taxPolicy),
            ];
        }

        if (empty($items)) {
            $this->session->flash('error', $this->translator->get('At least one line item is required.'));
            return $response->withHeader('Location', admin_url('/orders/create'))->withStatus(302);
        }

        $paymentMethod = trim((string) (is_scalar($body['payment_method'] ?? null) ? $body['payment_method'] : ''));
        if ($paymentMethod !== '' && !array_key_exists($paymentMethod, $this->availablePaymentMethods())) {
            $this->session->flash('error', $this->translator->get('Invalid payment method.'));
            return $response->withHeader('Location', admin_url('/orders/create'))->withStatus(302);
        }

        // --- Shipping & discount ---
        $shipping       = max(0.0, (float) str_replace(',', '.', $body['shipping'] ?? '0'));
        $manualDiscount = max(0.0, (float) str_replace(',', '.', $body['discount'] ?? '0'));
        $couponCode     = strtoupper(trim($body['coupon_code'] ?? ''));
        $couponDiscount = 0.0;
        $resolvedCode   = null;
        $usedCoupon     = null;

        if ($couponCode !== '') {
            $usedCoupon = $this->applicableCoupon($couponCode, $subtotal, $couponLines, $billing['email']);
            if ($usedCoupon !== null) {
                $couponDiscount = $usedCoupon->calculateDiscountForLines($couponLines);
                $resolvedCode   = $usedCoupon->getCode();
                if ($usedCoupon->hasFreeShipping()) {
                    $shipping = 0.0;
                }
            } else {
                $this->session->flash('warning', $this->translator->get(
                    'The coupon was not applied: it is not valid for these items or this customer.'
                ));
            }
        }

        $totalDiscount = min($manualDiscount + $couponDiscount, $subtotal + $shipping);

        // Prices are gross: extract the included VAT the way the checkout does.
        $goodsDiscount = min($totalDiscount, $subtotal);
        $tax           = InvoiceVatBreakdown::includedTax($shipping, $taxPolicy['rate']);
        foreach ($items as &$item) {
            if ($item['tax_rate'] <= 0.0) {
                $item['tax_rate'] = null;
                continue;
            }
            $share              = $subtotal > 0.0 ? $goodsDiscount * $item['subtotal'] / $subtotal : 0.0;
            $item['tax_amount'] = InvoiceVatBreakdown::includedTax($item['subtotal'] - $share, $item['tax_rate']);
            $tax += $item['tax_amount'];
        }
        unset($item);

        // --- Build order ---
        $status    = OrderStatus::isValid((string) ($body['status'] ?? '')) ? (string) $body['status'] : 'pending';
        $currency  = strtoupper(trim($body['currency'] ?? 'USD')) ?: 'USD';

        // --- Shipping address ---
        $shippingAddress = [
            'first_name' => trim($body['shipping_first_name'] ?? ''),
            'last_name'  => trim($body['shipping_last_name']  ?? ''),
            'company'    => trim($body['shipping_company']    ?? ''),
            'address_1'  => trim($body['shipping_address_1']  ?? ''),
            'address_2'  => trim($body['shipping_address_2']  ?? ''),
            'city'       => trim($body['shipping_city']       ?? ''),
            'state'      => trim($body['shipping_state']      ?? ''),
            'postcode'   => trim($body['shipping_postcode']   ?? ''),
            'country'    => trim($body['shipping_country']    ?? ''),
            'phone'      => trim($body['shipping_phone']      ?? ''),
        ];

        $order = new Order($this->orders->generateOrderNumber(), $billing);
        if (!empty(array_filter($shippingAddress))) {
            $order->setShippingAddress($shippingAddress);
        }
        $order->setItems($items);
        $order->setSubtotal(round($subtotal, 2));
        $order->setShipping(round($shipping, 2));
        $order->setDiscount(round($totalDiscount, 2));
        $order->setCouponCode($resolvedCode);
        $order->setStatus($status);
        $order->setCurrency($currency);
        $order->setPaymentMethod($paymentMethod !== '' ? $paymentMethod : null);
        $order->setCustomerNote(trim($body['customer_note'] ?? '') ?: null);
        if (!empty($body['transaction_id'])) {
            $order->setTransactionId(trim($body['transaction_id']));
        }
        if ($status === 'completed') {
            $order->setPaidAt(new \DateTimeImmutable());
        }
        $order->setTax(round($tax, 2));
        $order->setTotal(round($subtotal + $shipping - $totalDiscount, 2));

        $this->orders->save($order);
        if ($usedCoupon !== null) {
            $this->coupons->incrementUses((int) $usedCoupon->getId());
        }
        if (OrderStatus::isUnpaidTerminal($status) && $resolvedCode !== null) {
            $this->orderStatusEffects->syncCouponUsage($order, 'pending', $status);
        }
        $this->searchCache?->bump('order_search');

        if (in_array($order->getStatus(), OrderStatus::PAID, true)) {
            if ($order->getPaidAt() === null) {
                $order->setPaidAt(new \DateTimeImmutable());
                $this->orders->save($order);
            }
            $this->events->doAction('order.paid', $order);
            $this->orderStatusEffects->tagSubscriberPaid($order);
        }

        $statusLabel = OrderStatus::label($status);
        $this->orderLogs->add(
            $order->getId(),
            'order_created',
            $this->translator->get('Manual order created by admin. Initial status: ":status".', [':status' => $statusLabel])
        );
        $this->session->flash('success', $this->translator->get('Order #:number created.', [':number' => $order->getOrderNumber()]));

        return $response->withHeader('Location', admin_url('/orders/' . $order->getId()))->withStatus(302);
    }

    /**
     * @param array<string, mixed>|null $variation
     * @param array{regime:string,rate:float,zero_reason:string} $taxPolicy
     */
    private function manualLineVatRate(?Product $product, ?array $variation, string $country, array $taxPolicy): float
    {
        if ($taxPolicy['regime'] !== 'normal_vat') {
            return 0.0;
        }

        $override      = $product?->getVatCountryOverrides()[strtoupper($country)] ?? [];
        $overrideMode  = (string) ($override['mode'] ?? 'use_global');
        $variationMode = (string) ($variation['vat_mode'] ?? 'use_parent');

        $rate = match (true) {
            $overrideMode           === 'none'       => 0.0,
            $overrideMode           === 'custom'     => $override['rate']      ?? 0.0,
            $variationMode          === 'custom'     => $variation['vat_rate'] ?? 0.0,
            $variationMode          === 'use_global' => $taxPolicy['rate'],
            $product?->getVatMode() === 'custom'     => $product->getVatRate() ?? 0.0,
            default                                  => $taxPolicy['rate'],
        };

        return max(0.0, (float) $rate);
    }

    public function destroy(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);

        // The invoice lives in the order's log; deleting the order would destroy
        // a document that has to be retained (e.g. § 14b UStG, § 147 AO).
        if ($order !== null && $this->hasIssuedInvoice($order)) {
            $this->session->flash('error', $this->translator->get('Orders with an issued invoice cannot be deleted. Cancel the order instead.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        // A paid/processed order carries side effects (decremented stock,
        // total_sold). Reverse them before the rows disappear. The reversal
        // listener's atomic claim prevents double-restoration.
        if ($order !== null) {
            $wasProcessed = $order->isInventoryProcessed() === true || $order->getPaidAt() !== null;

            // A paid/processed order carries side effects (decremented stock,
            // total_sold). Reverse them before the rows disappear. The reversal
            // listener's atomic claim prevents double-restoration.
            if ($wasProcessed) {
                $this->events->doAction('order.reversed', $order);
            }

            // Return the coupon use — the order is being removed entirely.
            // The atomic claim guarantees a single return even when the use
            // was already returned by a prior status transition or by a
            // gateway "payment failed" / checkout-cancel event.
            $couponCode = $order->getCouponCode();
            if ($couponCode !== null && $couponCode !== ''
                                     && $this->orders->claimCouponReturn((int) $order->getId())
            ) {
                $coupon = $this->coupons->findByCode((string) $couponCode);
                if ($coupon !== null) {
                    $this->coupons->decrementUses((int) $coupon->getId());
                }
            }
        }

        $this->orders->delete((int) $args['id']);
        $this->searchCache?->bump('order_search');
        $this->session->flash('success', $this->translator->get('Order deleted.'));
        return $response->withHeader('Location', admin_url('/orders'))->withStatus(302);
    }

    private function hasIssuedInvoice(Order $order): bool
    {
        $orderId = (int) $order->getId();

        return $this->extractAllInvoiceVersions($this->orderLogs->findByOrderId($orderId)) !== []
            || ($this->invoices?->findByOrderId($orderId) ?? [])                           !== [];
    }

    public function addNote(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $body = (array) $request->getParsedBody();
        $note = trim($body['note'] ?? '');

        if ($note !== '') {
            $userId   = (int) $this->session->get('user_id');
            $addedBy  = (string) ($this->session->get('user_name') ?? 'Admin');
            $this->orderLogs->add(
                $order->getId(),
                'admin_note',
                $note,
                'note',
                $userId ?: null,
                $addedBy,
            );
            $this->session->flash('success', $this->translator->get('Note added.'));
        }

        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    public function sendCustomerEmail(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $body    = (array) $request->getParsedBody();
        $subject = trim($body['subject'] ?? '');
        $message = trim($body['message'] ?? '');

        if ($subject === '' || $message === '') {
            $this->session->flash('error', $this->translator->get('Subject and message are required.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $billing = $order->getBilling();
        $email   = $billing['email'] ?? null;

        if (empty($email)) {
            $this->session->flash('error', $this->translator->get('No customer email address on this order.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        if ($this->mail !== null) {
            try {
                $this->mail->sendTemplate(
                    $email,
                    $subject,
                    'mail/order-note',
                    ['order' => $order, 'message' => $message, 'subject' => $subject],
                    locale: $order->getLocale(),
                    recipientType: 'customer',
                );
            } catch (\Throwable $e) {
                error_log('[Order] Failed to send customer email for order #' . $order->getOrderNumber() . ': ' . $e->getMessage());
                $this->session->flash('error', $this->translator->get('Failed to send email: :message', [':message' => htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')]));
                return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
            }
        }

        $userId  = (int) $this->session->get('user_id');
        $addedBy = (string) ($this->session->get('user_name') ?? 'Admin');
        $this->orderLogs->add(
            $order->getId(),
            'email_sent',
            $this->translator->get('Email sent to :email. Subject: ":subject".', [':email' => $email, ':subject' => $subject]),
            'email',
            $userId ?: null,
            $addedBy,
        );

        $this->session->flash('success', $this->translator->get('Email sent to :email.', [':email' => htmlspecialchars($email, ENT_QUOTES, 'UTF-8')]));
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /** POST /admin/orders/{id}/send-email */
    public function sendEmail(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $body      = (array) $request->getParsedBody();
        $emailType = $body['email_type'] ?? 'custom';

        $email = $this->getCustomerEmail($order);
        if ($email === null) {
            $this->session->flash('error', $this->translator->get('No customer email address on this order.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        return match ($emailType) {
            'order_confirmation' => $this->resendOrderConfirmation($order, $email, $response, $args),
            'payment_received'   => $this->resendPaymentReceived($order, $email, $response, $args),
            'payment_link'       => $this->sendPaymentLinkEmail($order, $email, $response, $args),
            'invoice'            => $this->sendInvoiceToCustomer($request, $response, $args),
            default              => $this->sendCustomerEmail($request, $response, $args),
        };
    }

    private function getCustomerEmail(Order $order): ?string
    {
        $billing = $order->getBilling();
        $email   = $billing['email'] ?? null;
        return !empty($email) ? $email : null;
    }

    private function logEmailSent(Order $order, string $email, string $logDetail): void
    {
        $userId  = (int) $this->session->get('user_id');
        $addedBy = (string) ($this->session->get('user_name') ?? 'Admin');
        $this->orderLogs->add(
            $order->getId(),
            'email_sent',
            $logDetail,
            'email',
            $userId ?: null,
            $addedBy,
        );
    }

    /**
     * @return array{min: ?int, max: ?int}
     */
    private function orderShippingEstimate(Order $order): array
    {
        return $this->orderEstimator->estimate($order);
    }

    private function resendOrderConfirmation(Order $order, string $email, Response $response, array $args): Response
    {
        $manuals             = [];
        $variationsByProduct = [];
        $productsById        = [];
        foreach ($order->getItems() as $item) {
            $productId   = (int) ($item['product_id'] ?? 0);
            $variationId = (int) ($item['variation_id'] ?? 0);
            $key         = $productId . ':' . $variationId;
            if ($productId <= 0 || array_key_exists($key, $manuals)) {
                continue;
            }
            $product = $productsById[$productId] ??= $this->products->findById($productId);
            if ($product === null) {
                continue;
            }

            $documents          = $product->getManualDocuments();
            $manuals[$productId] ??= $documents;

            if ($variationId > 0) {
                $variationsByProduct[$productId] ??= $this->products->findVariationsByProductId($productId);
                foreach ($variationsByProduct[$productId] as $variation) {
                    if ((int) ($variation['id'] ?? 0) !== $variationId) {
                        continue;
                    }
                    $variationDocuments = is_string($variation['manual_documents'] ?? null)
                        ? json_decode($variation['manual_documents'], true)
                        : ($variation['manual_documents'] ?? []);
                    if (is_array($variationDocuments)) {
                        foreach ($variationDocuments as $document) {
                            if (is_array($document) && !empty($document['url'])) {
                                $documents[] = $document;
                            }
                        }
                    }
                    break;
                }
            }

            $seen      = [];
            $documents = array_values(array_filter($documents, static function ($document) use (&$seen): bool {
                $url = (string) ($document['url'] ?? '');
                if ($url === '' || isset($seen[$url])) {
                    return false;
                }
                $seen[$url] = true;

                return true;
            }));

            $manuals[$key] = $documents;
        }

        $hasShippableItems = false;
        foreach ($order->getItems() as $item) {
            $product = $productsById[(int) ($item['product_id'] ?? 0)] ?? null;
            if ($product !== null && !$product->isDigital()) {
                $hasShippableItems = true;
                break;
            }
        }

        $templateData = [
            'order'                  => $order,
            'manuals'                => $manuals,
            'policy_links'           => $this->policyLinks(),
            'downloads'              => $this->downloadRepo?->findGrantsByOrderId($order->getId()) ?? [],
            'refund_request'         => $this->buildRefundRequestPayload($order),
            'shipping_estimate'      => $this->orderShippingEstimate($order),
            'order_status_url'       => absolute_url('/checkout/success', [], ['lang' => $order->getLocale(), 'order' => $order->getOrderNumber()]),
            'has_shippable_items'    => $hasShippableItems,
            'return_shipping_payer'  => (string) ($this->settings->get('return_shipping_payer', 'customer') ?? 'customer'),
            'refund_period_days'     => max(1, (int) ($this->settings->get('refund_period_days', '14') ?? 14)),
        ];

        try {
            $this->mail?->sendTemplate(
                $email,
                'Order Confirmation — #' . $order->getOrderNumber(),
                'mail/order-confirmation',
                $templateData,
                locale: $order->getLocale(),
                recipientType: 'customer',
            );
        } catch (\Throwable $e) {
            $this->session->flash('error', $this->translator->get('Failed to send order confirmation: :message', [':message' => htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')]));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $this->logEmailSent($order, $email, $this->translator->get('Order confirmation resent to :email.', [':email' => $email]));
        $this->session->flash('success', $this->translator->get('Order confirmation sent to :email.', [':email' => htmlspecialchars($email, ENT_QUOTES, 'UTF-8')]));
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    private function resendPaymentReceived(Order $order, string $email, Response $response, array $args): Response
    {
        $templateData = [
            'order'              => $order,
            'policy_links'       => $this->policyLinks(),
            'downloads'          => $this->downloadRepo?->findGrantsByOrderId($order->getId()) ?? [],
            'refund_request'     => $this->buildRefundRequestPayload($order),
            'shipping_estimate'  => $this->orderShippingEstimate($order),
            'order_status_url'   => absolute_url('/checkout/success', [], ['lang' => $order->getLocale(), 'order' => $order->getOrderNumber()]),
            'refund_period_days' => max(1, (int) ($this->settings->get('refund_period_days', '14') ?? 14)),
        ];

        try {
            $this->mail?->sendTemplate(
                $email,
                'Payment Received — #' . $order->getOrderNumber(),
                'mail/payment-received',
                $templateData,
                locale: $order->getLocale(),
                recipientType: 'customer',
            );
        } catch (\Throwable $e) {
            $this->session->flash('error', $this->translator->get('Failed to send payment received email: :message', [':message' => htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')]));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $this->logEmailSent($order, $email, $this->translator->get('Payment received email resent to :email.', [':email' => $email]));
        $this->session->flash('success', $this->translator->get('Payment received email sent to :email.', [':email' => htmlspecialchars($email, ENT_QUOTES, 'UTF-8')]));
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    private function sendPaymentLinkEmail(Order $order, string $email, Response $response, array $args): Response
    {
        $token = bin2hex(random_bytes(32));
        $order->setPaymentToken($token);
        $this->orders->save($order);

        $link = __require_app_url() . '/pay/' . $token;

        $isBankTransfer = BankTransferDetailsService::isBankTransferMethod($order->getPaymentMethod());
        $this->orderLogs->add(
            $order->getId(),
            'payment_link_generated',
            $isBankTransfer
                ? $this->translator->get('Bank transfer instruction link generated and sent to customer: :link', [':link' => $link])
                : $this->translator->get('Payment link generated and sent to customer: :link', [':link' => $link])
        );

        $templateData   = [
            'order'            => $order,
            'payment_link'     => $link,
            'is_bank_transfer' => $isBankTransfer,
        ];
        if ($isBankTransfer && $this->bankTransferDetails !== null) {
            $templateData += $this->bankTransferDetails->forOrder($order);
        }

        try {
            $this->mail?->sendTemplate(
                $email,
                $isBankTransfer
                    ? 'Bank Transfer Instructions — Order #' . $order->getOrderNumber()
                    : 'Payment Link — Order #' . $order->getOrderNumber(),
                'mail/payment-link',
                $templateData,
                locale: $order->getLocale(),
                recipientType: 'customer',
            );
        } catch (\Throwable $e) {
            $this->session->flash('error', $this->translator->get('Failed to send payment link email: :message', [':message' => htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')]));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $logDetail = $isBankTransfer
            ? $this->translator->get('Bank transfer instructions email sent to :email.', [':email' => $email])
            : $this->translator->get('Payment link email sent to :email.', [':email' => $email]);
        $this->logEmailSent($order, $email, $logDetail);
        $this->session->flash(
            'success',
            $isBankTransfer
                ? $this->translator->get('Bank transfer instructions sent to :email.', [':email' => htmlspecialchars($email, ENT_QUOTES, 'UTF-8')])
                : $this->translator->get('Payment link generated and sent to :email.', [':email' => htmlspecialchars($email, ENT_QUOTES, 'UTF-8')])
        );
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /** POST /admin/orders/{id}/tracking */
    public function updateTracking(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $body     = (array) $request->getParsedBody();
        $carrier  = trim((string) ($body['carrier'] ?? ''));
        $trackNum = trim((string) ($body['tracking_number'] ?? $body['tracking_url'] ?? ''));

        // The "notify" button sends value "1" (Notify) or "0" (Save only).
        // We check if it's set and explicitly truthy.
        $notify = isset($body['notify']) && (string) $body['notify'] === '1';

        if ($trackNum === '') {
            $this->session->flash('error', $this->translator->get('Tracking number is required.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $this->updateOrderTracking->execute(
            $order,
            $carrier,
            $trackNum,
            $notify,
            (string) ($this->session->get('user_name') ?? 'Admin'),
            (int) $this->session->get('user_id'),
        );

        $this->session->flash('success', $notify ? $this->translator->get('Tracking saved and customer notified.') : $this->translator->get('Tracking saved.'));

        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /** POST /admin/orders/{id}/delivered — starts the withdrawal period. */
    public function updateDeliveredAt(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $body  = (array) $request->getParsedBody();
        $value = trim((string) ($body['delivered_at'] ?? ''));

        if ($value !== '' && !self::isIsoDate($value)) {
            $this->session->flash('error', $this->translator->get('Enter a valid delivery date.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        if ($value !== '') {
            $order->setDeliveredAt(new \DateTimeImmutable($value . ' 12:00:00'));
            $order->setDeliveredAtSource(Order::DELIVERY_SOURCE_MANUAL);
        } else {
            $order->setDeliveredAt(null);
        }

        $this->orders->save($order);
        $this->orderLogs->add(
            (int) $order->getId(),
            'delivery_date',
            $value !== ''
                ? $this->translator->get('Delivery recorded on :date — the withdrawal period starts here.', [':date' => $value])
                : $this->translator->get('Delivery date cleared.'),
            'system',
            (int) ($this->session->get('user_id') ?? 0),
            (string) ($this->session->get('user_name') ?? 'Admin'),
        );
        $this->session->flash('success', $value !== '' ? $this->translator->get('Delivery date saved.') : $this->translator->get('Delivery date cleared.'));

        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /**
     * Invoices issued before the legal fields existed carry no delivery date,
     * tax number or rate split; fill those from the order and the settings so
     * older invoices still render a complete document.
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function enrichInvoiceSnapshot(array $snapshot, Order $order): array
    {
        $snapshot['order_number'] ??= $order->getOrderNumber();

        if (!isset($snapshot['delivery_date']) || (string) $snapshot['delivery_date'] === '') {
            $delivered                           = $order->getDeliveredAt();
            $snapshot['delivery_date']           = ($delivered ?? $order->getPaidAt() ?? $order->getCreatedAt())?->format('Y-m-d');
            $snapshot['delivery_date_estimated'] = !$order->hasConfirmedDelivery();
        }

        $snapshot['shop']['tax_number'] ??= (string) ($this->settings->get('shop_tax_number', '') ?? '');

        if (!isset($snapshot['vat_breakdown']) || !is_array($snapshot['vat_breakdown'])) {
            $snapshot['vat_breakdown'] = (new InvoiceVatBreakdown())->build($order, (float) ($snapshot['tax_rate'] ?? 0));
        }

        return $snapshot;
    }

    /**
     * Builds policy page URLs from settings (returns/privacy/terms).
     */
    private function policyLinks(): array
    {
        $base  = __require_app_url();
        $keys  = ['returns' => 'policy_page_returns', 'privacy' => 'policy_page_privacy', 'terms' => 'policy_page_terms'];
        $links = [];
        foreach ($keys as $label => $settingKey) {
            $slug = trim($this->settings->get($settingKey, '') ?? '');
            if ($slug !== '') {
                $links[$label] = $base . '/' . $slug;
            }
        }
        if (($this->settings->get('compliance_withdrawal_function', '0') ?? '0') === '1') {
            $links['withdrawal'] = $base . '/withdrawal';
        }
        return $links;
    }

    /**
     * @return array{status:string,reason:?string,requested_at:?string,deadline:?string}
     */
    private function buildRefundRequestPayload(Order $order): array
    {
        $reason      = null;
        $requestedAt = null;

        $logs = $this->orderLogs->findByOrderId($order->getId());
        foreach ($logs as $log) {
            if ($log->getEvent() === 'refund_requested') {
                $requestedAt = $log->getCreatedAt()->format('Y-m-d H:i');
                $note        = (string) ($log->getNote() ?? '');
                if (str_starts_with($note, 'Customer reason: ')) {
                    $reason = trim(substr($note, strlen('Customer reason: ')));
                }
            }
        }

        $deadline = $order->getCreatedAt()?->modify('+14 days')->format('Y-m-d H:i');

        return [
            'status'       => $order->getStatus(),
            'reason'       => $reason,
            'requested_at' => $requestedAt,
            'deadline'     => $deadline,
        ];
    }

    public function deleteLog(Request $request, Response $response, array $args): Response
    {
        $orderId = (int) $args['id'];
        $logId   = (int) $args['logId'];

        // Fetch all logs for this order and verify the log belongs to it and is a note
        $logs = $this->orderLogs->findByOrderId($orderId);
        foreach ($logs as $log) {
            if ($log->getId() === $logId && $log->getType() === 'note') {
                $this->orderLogs->delete($logId);
                $this->session->flash('success', $this->translator->get('Note deleted.'));
                break;
            }
        }

        return $response->withHeader('Location', admin_url('/orders/' . $orderId))->withStatus(302);
    }

    /** @return list<string> slugs of gateways registered in the DI container */
    private function registeredGatewayNames(): array
    {
        $names = [];
        foreach (
            [$this->stripeGateway, $this->paypalGateway, $this->mollieGateway, $this->twoCheckoutGateway, $this->checkoutComGateway] as $gw
        ) {
            if ($gw !== null) {
                $names[] = $gw->getName();
            }
        }
        return $names;
    }

    public function generatePaymentLink(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $method         = trim((string) ($order->getPaymentMethod() ?? ''));
        $isBankTransfer = BankTransferDetailsService::isBankTransferMethod($method);
        $gatewayNames   = $this->registeredGatewayNames();
        if (!$isBankTransfer && ($method === '' || !in_array($method, $gatewayNames, true))) {
            $this->session->flash('error', $this->translator->get('Payment links require an online payment method. Change the payment method first.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        // Always regenerate so the old link is invalidated
        $token = bin2hex(random_bytes(32));
        $order->setPaymentToken($token);
        $this->orders->save($order);

        $link      = __require_app_url() . '/pay/' . $token;
        $logDetail = $isBankTransfer
            ? $this->translator->get('Bank transfer instruction link generated by admin: :link', [':link' => $link])
            : $this->translator->get('Payment link generated by admin: :link', [':link' => $link]);
        $this->orderLogs->add(
            $order->getId(),
            'payment_link_generated',
            $logDetail
        );
        $this->session->flash('payment_link', $link);
        $this->session->flash(
            'success',
            $isBankTransfer
                ? $this->translator->get('Bank transfer instruction link generated.')
                : $this->translator->get('Payment link generated.')
        );

        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /** POST /admin/orders/{id}/invoice/issue */
    public function issueInvoice(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $logs     = $this->orderLogs->findByOrderId($order->getId());
        $versions = $this->extractAllInvoiceVersions($logs);
        $previous = $versions === [] ? null : end($versions);
        $revision = count($versions) + 1;
        $event    = $previous === null ? 'invoice_issued' : 'invoice_reissued';

        $snapshot = $this->buildInvoiceSnapshot($order, $logs);

        $precedingNumber = $previous !== null
            ? (string) ($previous['snapshot']['invoice_number'] ?? '')
            : '';

        $snapshot['revision']       = $revision;
        $snapshot['invoice_number'] = $this->invoices !== null
            ? $this->invoices->nextInvoiceNumber($this->invoiceNumberPrefix())
            : $this->versionedInvoiceNumber((string) $snapshot['invoice_number'], $revision);
        $snapshot['number_final']   = true;
        $snapshot['supersedes']     = $precedingNumber !== '' ? $precedingNumber : null;

        if ($this->invoices !== null) {
            $invoice = new Invoice($snapshot['invoice_number'], (int) $order->getId(), $order->getOrderNumber());
            $invoice->setSeries($this->invoiceNumberPrefix());
            $invoice->setRevision($revision);
            if ((int) ($previous['snapshot']['invoice_id'] ?? 0) > 0) {
                $invoice->corrects((int) $previous['snapshot']['invoice_id']);
            }
            $invoice->setCurrency($order->getCurrency());
            $invoice->setTotal((float) ($snapshot['total'] ?? $order->getTotal()));
            $invoice->setTax((float) ($snapshot['tax'] ?? $order->getTax()));
            $invoice->setIssuedAt(new \DateTimeImmutable((string) ($snapshot['issued_at'] ?? 'now')));
            $invoice->setSnapshot($snapshot);

            if ($this->einvoicingEnabled()) {
                $xml = $this->renderInvoiceXml($snapshot, $snapshot['supersedes']);
                if ($xml !== null) {
                    $invoice->setXml($xml);
                    $invoice->setHash(hash('sha256', $xml));
                }
            }

            $this->invoices->save($invoice);

            $snapshot['invoice_id']     = $invoice->getId();
            $snapshot['invoice_number'] = $invoice->getInvoiceNumber();
        }
        $this->orderLogs->add(
            $order->getId(),
            $event,
            json_encode($snapshot, JSON_UNESCAPED_SLASHES),
            'system',
            (int) $this->session->get('user_id'),
            (string) ($this->session->get('user_name') ?? 'Admin'),
        );

        $this->session->flash('success', $event === 'invoice_reissued'
            ? $this->translator->get('Invoice reissued with latest totals: :number', [':number' => $snapshot['invoice_number']])
            : $this->translator->get('Invoice issued: :number', [':number' => $snapshot['invoice_number']]));
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /**
     * Invoices are legal documents: they are always issued in the store's
     * default frontend language, never in the customer's or the admin's
     * locale, so the document stays identical for every recipient and for the
     * tax office. Returns the locale that was active before the switch.
     */
    private function applyStorefrontLocale(): string
    {
        $default  = (string) ($this->settings->get('default_locale', $this->settings->get('locale', 'en')) ?? 'en');
        $original = $this->translator->getLocale();
        $this->translator->setLocale($default !== '' ? $default : 'en');

        return $original;
    }

    /** GET /admin/orders/{id}/invoice */
    public function viewInvoice(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $logs     = $this->orderLogs->findByOrderId($order->getId());
        $versions = $this->extractAllInvoiceVersions($logs);
        if ($versions === []) {
            $this->session->flash('error', $this->translator->get('Issue invoice first.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $query      = $request->getQueryParams();
        $resolved   = $this->resolveInvoiceVersion($versions, (int) ($query['log'] ?? 0));
        $snapshot   = $this->enrichInvoiceSnapshot($resolved['snapshot'], $order);
        $latest     = end($versions);
        $isLatest   = $resolved['log_id'] === $latest['log_id'];

        $originalLocale = $this->applyStorefrontLocale();
        try {
            return $this->twig->render($response, 'admin/orders/invoice.twig', [
                'order'          => $order,
                'invoice'        => $snapshot,
                'logo_data_uri'  => $this->invoiceLogoDataUri(),
                'pdf_available'  => $this->pdfGenerator?->isAvailable() ?? false,
                'is_latest'      => $isLatest,
                'latest_invoice' => $isLatest ? null : $latest['snapshot'],
                'prev_number'    => $this->previousInvoiceNumber($snapshot),
            ]);
        } finally {
            $this->translator->setLocale($originalLocale);
        }
    }

    /** GET /admin/orders/{id}/invoice/pdf */
    public function downloadPdf(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $logs     = $this->orderLogs->findByOrderId($order->getId());
        $versions = $this->extractAllInvoiceVersions($logs);
        if ($versions === []) {
            $this->session->flash('error', $this->translator->get('Issue invoice first.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $query    = $request->getQueryParams();
        $resolved = $this->resolveInvoiceVersion($versions, (int) ($query['log'] ?? 0));
        $snapshot = $this->enrichInvoiceSnapshot($resolved['snapshot'], $order);
        $latest   = end($versions);
        $isLatest = $resolved['log_id'] === $latest['log_id'];

        if ($this->pdfGenerator === null || !$this->pdfGenerator->isAvailable()) {
            $this->session->flash('error', $this->translator->get('PDF generation is not available — missing PHP extension (dom). Install php-xml package and restart your web server.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $originalLocale = $this->applyStorefrontLocale();
        try {
            $html = $this->twig->getEnvironment()->render('pdf/invoice.twig', [
                'order'          => $order,
                'invoice'        => $snapshot,
                'logo_data_uri'  => $this->invoiceLogoDataUri(),
                'is_latest'      => $isLatest,
                'latest_invoice' => $isLatest ? null : $latest['snapshot'],
                'prev_number'    => $this->previousInvoiceNumber($snapshot),
            ]);
        } finally {
            $this->translator->setLocale($originalLocale);
        }

        $pdfBinary = $this->pdfGenerator->generate($html);
        $filename  = preg_replace('/[^A-Za-z0-9._-]+/', '', (string) ($snapshot['invoice_number'] ?? 'invoice')) . '.pdf';

        $response->getBody()->write($pdfBinary);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Content-Length', (string) strlen($pdfBinary));
    }

    /** GET /admin/orders/{id}/invoice/xml */
    public function downloadXml(Request $request, Response $response, array $args): Response
    {
        if (!$this->einvoicingEnabled() || $this->ublBuilder === null) {
            return $response->withStatus(404);
        }

        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $versions = $this->extractAllInvoiceVersions($this->orderLogs->findByOrderId($order->getId()));
        if ($versions === []) {
            $this->session->flash('error', $this->translator->get('Issue invoice first.'));

            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $snapshot = $this->enrichInvoiceSnapshot(
            $this->resolveInvoiceVersion($versions, (int) ($request->getQueryParams()['log'] ?? 0))['snapshot'],
            $order,
        );
        $xml = $this->issuedInvoiceXml((string) ($snapshot['invoice_number'] ?? ''))
            ?? $this->renderInvoiceXml($snapshot, $this->previousInvoiceNumber($snapshot));

        if ($xml === null) {
            $this->session->flash('error', $this->translator->get('Could not generate the e-invoice XML.'));

            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '', (string) ($snapshot['invoice_number'] ?? 'invoice')) . '.xml';

        $response->getBody()->write($xml);

        return $response
            ->withHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Content-Length', (string) strlen($xml));
    }

    /** GET /admin/orders/{id}/invoice/zugferd */
    public function downloadZugferd(Request $request, Response $response, array $args): Response
    {
        if (!$this->einvoicingEnabled() || $this->zugferdBuilder === null) {
            return $response->withStatus(404);
        }

        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        $logs     = $this->orderLogs->findByOrderId($order->getId());
        $versions = $this->extractAllInvoiceVersions($logs);
        if ($versions === []) {
            $this->session->flash('error', $this->translator->get('Issue invoice first.'));

            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        if ($this->pdfGenerator === null || !$this->pdfGenerator->isAvailable()) {
            $this->session->flash('error', $this->translator->get('PDF generation is not available — missing PHP extension (dom). Install php-xml package and restart your web server.'));

            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $resolved = $this->resolveInvoiceVersion($versions, (int) ($request->getQueryParams()['log'] ?? 0));
        $snapshot = $this->enrichInvoiceSnapshot($resolved['snapshot'], $order);
        $latest   = end($versions);
        $isLatest = $resolved['log_id'] === $latest['log_id'];

        $originalLocale = $this->applyStorefrontLocale();
        try {
            $html = $this->twig->getEnvironment()->render('pdf/invoice.twig', [
                'order'          => $order,
                'invoice'        => $snapshot,
                'logo_data_uri'  => $this->invoiceLogoDataUri(),
                'is_latest'      => $isLatest,
                'latest_invoice' => $isLatest ? null : $latest['snapshot'],
                'prev_number'    => $this->previousInvoiceNumber($snapshot),
            ]);
        } finally {
            $this->translator->setLocale($originalLocale);
        }

        try {
            $hybrid = $this->zugferdBuilder->build(
                En16931Invoice::fromSnapshot($snapshot, $this->previousInvoiceNumber($snapshot)),
                $this->pdfGenerator->generate($html),
            );
        } catch (\Throwable $e) {
            error_log('[Order] ZUGFeRD build failed: ' . $e->getMessage());
            $this->session->flash('error', $this->translator->get('Could not build the ZUGFeRD PDF.'));

            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '', (string) ($snapshot['invoice_number'] ?? 'invoice')) . '-zugferd.pdf';

        $response->getBody()->write($hybrid);

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Content-Length', (string) strlen($hybrid));
    }

    private function invoiceNumberPrefix(): string
    {
        $prefix = strtoupper(trim((string) ($this->settings->get('invoice_number_prefix', 'INV') ?? 'INV')));

        return $prefix !== '' ? $prefix : 'INV';
    }

    private function einvoicingEnabled(): bool
    {
        return (string) ($this->settings->get('invoice_einvoicing_enabled', '0') ?? '0') === '1';
    }

    /** The document frozen at issue time; later code or settings must not alter it. */
    private function issuedInvoiceXml(string $invoiceNumber): ?string
    {
        $invoice = $invoiceNumber !== '' ? $this->invoices?->findByInvoiceNumber($invoiceNumber) : null;
        $xml     = (string) $invoice?->getXml();

        return $xml !== '' && hash_equals((string) $invoice?->getHash(), hash('sha256', $xml)) ? $xml : null;
    }

    /** @param array<string, mixed> $snapshot */
    private function renderInvoiceXml(array $snapshot, ?string $precedingNumber): ?string
    {
        if ($this->ublBuilder === null) {
            return null;
        }

        try {
            return $this->ublBuilder->build(En16931Invoice::fromSnapshot($snapshot, $precedingNumber));
        } catch (\Throwable $e) {
            error_log('[Order] Invoice XML generation failed: ' . $e->getMessage());

            return null;
        }
    }

    /** POST /admin/orders/{id}/invoice/send */
    public function sendInvoiceToCustomer(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->findById((int) $args['id']);
        if ($order === null) {
            return $response->withStatus(404);
        }

        if ($this->mail === null) {
            $this->session->flash('error', $this->translator->get('Mail service is not configured.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $logs     = $this->orderLogs->findByOrderId($order->getId());
        $versions = $this->extractAllInvoiceVersions($logs);
        if ($versions === []) {
            $this->session->flash('error', $this->translator->get('Issue invoice first.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $body     = (array) $request->getParsedBody();
        $query    = $request->getQueryParams();
        $resolved = $this->resolveInvoiceVersion($versions, (int) ($body['log'] ?? $query['log'] ?? 0));
        $snapshot = $this->enrichInvoiceSnapshot($resolved['snapshot'], $order);
        $latest   = end($versions);
        $isLatest = $resolved['log_id'] === $latest['log_id'];

        $email = (string) ($snapshot['billing']['email'] ?? '');
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->session->flash('error', $this->translator->get('Invoice cannot be sent: customer email is missing/invalid.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        try {
            $attachments = [];

            $mailDriver   = $this->settings->get('mail_driver', 'log');
            $pdfAvailable = $this->pdfGenerator !== null && $this->pdfGenerator->isAvailable();

            if ($mailDriver !== 'log' && $pdfAvailable) {
                $originalLocale = $this->applyStorefrontLocale();
                try {
                    $pdfHtml = $this->twig->getEnvironment()->render('pdf/invoice.twig', [
                        'order'          => $order,
                        'invoice'        => $snapshot,
                        'logo_data_uri'  => $this->invoiceLogoDataUri(),
                        'is_latest'      => $isLatest,
                        'latest_invoice' => $isLatest ? null : $latest['snapshot'],
                        'prev_number'    => $this->previousInvoiceNumber($snapshot),
                    ]);
                } finally {
                    $this->translator->setLocale($originalLocale);
                }
                $pdfBinary     = $this->pdfGenerator->generate($pdfHtml);
                $attachments[] = [
                    'name'    => preg_replace('/[^A-Za-z0-9._-]+/', '', (string) ($snapshot['invoice_number'] ?? 'invoice')) . '.pdf',
                    'content' => $pdfBinary,
                    'mime'    => 'application/pdf',
                ];
            }

            if ($mailDriver !== 'log' && !$pdfAvailable) {
                $this->session->flash('warning', $this->translator->get('PDF attachment could not be generated — missing PHP extension (dom). Email sent without PDF.'));
            }

            $this->mail->sendTemplate(
                $email,
                $this->translator->get('Invoice :number', [':number' => ($snapshot['invoice_number'] ?? ('INV-' . $order->getOrderNumber()))], $order->getLocale()),
                'mail/invoice',
                [
                    'order'          => $order,
                    'invoice'        => $snapshot,
                    'is_latest'      => $isLatest,
                    'latest_invoice' => $isLatest ? null : $latest['snapshot'],
                    'prev_number'    => $this->previousInvoiceNumber($snapshot),
                ],
                null,
                null,
                $attachments,
                locale: $order->getLocale(),
                recipientType: 'customer',
            );
        } catch (\Throwable $e) {
            $this->session->flash('error', $this->translator->get('Invoice email failed: :message', [':message' => htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')]));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }

        $this->orderLogs->add(
            $order->getId(),
            'invoice_sent',
            $this->translator->get('Invoice :number sent to :email.', [':number' => $snapshot['invoice_number'] ?? '', ':email' => $email]),
            'email',
            (int) $this->session->get('user_id'),
            (string) ($this->session->get('user_name') ?? 'Admin'),
        );

        $this->session->flash('success', $this->translator->get('Invoice :number sent to customer.', [':number' => (string) ($snapshot['invoice_number'] ?? '')]));
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    private function sendRefundReviewEmail(Order $order, bool $approved, string $note): void
    {
        if ($this->mail === null) {
            return;
        }

        $billing = $order->getBilling();
        $email   = $billing['email'] ?? null;
        if (empty($email)) {
            return;
        }

        try {
            $this->mail->sendTemplate(
                $email,
                $this->translator->get($approved ? 'Refund Request Approved — #:number' : 'Refund Request Rejected — #:number', [':number' => $order->getOrderNumber()], $order->getLocale()),
                'mail/refund-request-reviewed',
                [
                    'order'            => $order,
                    'approved'         => $approved,
                    'note'             => $note,
                    'order_status_url' => absolute_url('/checkout/success', [], ['lang' => $order->getLocale(), 'order' => $order->getOrderNumber()]),
                ],
                locale: $order->getLocale(),
                recipientType: 'customer',
            );
        } catch (\Throwable $e) {
            error_log('[Order] Failed to send refund review email for order #' . $order->getOrderNumber() . ': ' . $e->getMessage());
        }
    }

    /** @param array<int, OrderLog> $logs */
    private function extractRefundIdFromLogs(array $logs): ?string
    {
        for ($i = count($logs) - 1; $i >= 0; $i--) {
            $log = $logs[$i];
            if ($log->getEvent() !== 'payment_refunded') {
                continue;
            }

            $note = (string) ($log->getNote() ?? '');
            if ($note !== '' && preg_match(self::REFUND_ID_PATTERN, $note, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    /** @param array<int, OrderLog> $logs */
    private function extractInvoiceSnapshotFromLogs(array $logs): ?array
    {
        $versions = $this->extractAllInvoiceVersions($logs);
        if ($versions === []) {
            return null;
        }

        return end($versions)['snapshot'];
    }

    /**
     * All issued invoice versions, oldest first. Revision numbers are derived
     * from position (1-based) so pre-existing snapshots without a stored
     * revision resolve deterministically. System log rows are append-only,
     * therefore positions are stable (GoBD audit trail).
     *
     * @param array<int, OrderLog> $logs
     * @return list<array{log_id:int,revision:int,event:string,snapshot:array<string,mixed>,created_at:\DateTimeImmutable,added_by:?string}>
     */
    private function extractAllInvoiceVersions(array $logs): array
    {
        $versions = [];
        foreach ($logs as $log) {
            if (!in_array($log->getEvent(), ['invoice_issued', 'invoice_reissued'], true)) {
                continue;
            }
            $decoded = json_decode((string) ($log->getNote() ?? ''), true);
            if (!is_array($decoded)) {
                continue;
            }
            $revision                  = count($versions) + 1;
            $decoded['revision']       = $revision;
            $decoded['invoice_number'] = !empty($decoded['number_final'])
                ? (string) ($decoded['invoice_number'] ?? '')
                : $this->versionedInvoiceNumber((string) ($decoded['invoice_number'] ?? 'INV-'), $revision);
            $versions[] = [
                'log_id'     => (int) $log->getId(),
                'revision'   => $revision,
                'event'      => $log->getEvent(),
                'snapshot'   => $decoded,
                'created_at' => $log->getCreatedAt(),
                'added_by'   => $log->getAddedBy(),
            ];
        }

        return $versions;
    }

    /**
     * @param list<array{log_id:int,revision:int,event:string,snapshot:array<string,mixed>,created_at:\DateTimeImmutable,added_by:?string}> $versions
     * @return array{log_id:int,revision:int,event:string,snapshot:array<string,mixed>,created_at:\DateTimeImmutable,added_by:?string}
     */
    private function resolveInvoiceVersion(array $versions, int $logId): array
    {
        foreach ($versions as $version) {
            if ($version['log_id'] === $logId) {
                return $version;
            }
        }

        return end($versions);
    }

    private function versionedInvoiceNumber(string $baseNumber, int $revision): string
    {
        $base = (string) preg_replace('/-R\d+$/', '', $baseNumber);
        if ($base === '') {
            $base = $baseNumber;
        }

        return $revision <= 1 ? $base : $base . '-R' . $revision;
    }

    /** @param array<string,mixed> $snapshot */
    private function previousInvoiceNumber(array $snapshot): ?string
    {
        if (!empty($snapshot['supersedes'])) {
            return (string) $snapshot['supersedes'];
        }

        $revision = (int) ($snapshot['revision'] ?? 1);
        if ($revision <= 1) {
            return null;
        }
        $base = (string) preg_replace('/-R\d+$/', '', (string) ($snapshot['invoice_number'] ?? ''));
        if ($base === '') {
            return null;
        }

        return $revision === 2 ? $base : $base . '-R' . ($revision - 1);
    }

    /** @param array<int, OrderLog> $logs */
    /** Inline the site logo so Dompdf needs no remote fetch and the invoice stays offline-safe. */
    private function invoiceLogoDataUri(): ?string
    {
        $logo = (string) ($this->settings->get('site_logo', '') ?? '');
        if ($logo === '') {
            return null;
        }

        $path = (string) (parse_url($logo, PHP_URL_PATH) ?? '');
        $pos  = strpos($path, 'uploads/');
        if ($pos === false) {
            return null;
        }

        $relative = substr($path, $pos);
        $file     = storage_path($relative);
        if (!is_file($file)) {
            $file = public_path($relative);
        }
        if (!is_file($file)) {
            return null;
        }

        $mime = (string) (@mime_content_type($file) ?: '');
        if (!str_starts_with($mime, 'image/')) {
            return null;
        }

        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($file));
    }

    private function buildInvoiceSnapshot(Order $order, array $logs): array
    {
        $refunds       = $this->collectRefundLinesFromLogs($logs, $order->getCurrency());
        $refundedTotal = array_reduce($refunds, static fn (float $carry, array $line) => $carry + (float) ($line['amount'] ?? 0.0), 0.0);

        // Resolve tax policy based on order's billing country
        $billingCountry = strtoupper(trim((string) ($order->getBilling()['country'] ?? '')));
        $taxPolicy      = $this->resolveTaxPolicyForCountry($billingCountry);
        $taxRegime      = $taxPolicy['regime'];
        $taxRate        = $taxPolicy['rate'];
        $taxZeroReason  = $taxPolicy['zero_reason'];

        return [
            'invoice_number'          => 'INV-' . $order->getOrderNumber(),
            'issued_at'               => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'order_number'            => $order->getOrderNumber(),
            'delivery_date'           => ($order->getDeliveredAt() ?? $order->getPaidAt() ?? $order->getCreatedAt())?->format('Y-m-d'),
            'delivery_date_estimated' => !$order->hasConfirmedDelivery(),
            'currency'                => $order->getCurrency(),
            'age_confirmed_at'        => $order->getAgeConfirmedAt()?->format('Y-m-d H:i:s'),
            'shop'                    => [
                'company_name' => (string) ($this->settings->get('shop_company_name', '') ?? ''),
                'address_1'    => (string) ($this->settings->get('shop_address_1', '') ?? ''),
                'address_2'    => (string) ($this->settings->get('shop_address_2', '') ?? ''),
                'city'         => (string) ($this->settings->get('shop_city', '') ?? ''),
                'state'        => (string) ($this->settings->get('shop_state', '') ?? ''),
                'postcode'     => (string) ($this->settings->get('shop_postcode', '') ?? ''),
                'country'      => (string) ($this->settings->get('shop_country', '') ?? ''),
                'phone'        => (string) ($this->settings->get('shop_phone', '') ?? ''),
                'email'        => (string) ($this->settings->get('shop_email', '') ?? ''),
                'vat_number'   => (string) ($this->settings->get('shop_vat_number', '') ?? ''),
                'tax_number'   => (string) ($this->settings->get('shop_tax_number', '') ?? ''),
                // XRechnung needs the payee account next to the credit transfer code.
                'banktransfer_iban' => (string) ($this->settings->get('banktransfer_iban', '') ?? ''),
            ],
            'vat_breakdown'   => (new InvoiceVatBreakdown())->build($order, $taxRate),
            'billing'         => $order->getBilling(),
            'shipping_to'     => $order->getShippingAddress(),
            'payment_method'  => (string) ($order->getPaymentMethod() ?? ''),
            'paid_at'         => $order->getPaidAt()?->format('Y-m-d H:i:s'),
            'reverse_charge'  => ((string) ($order->getBilling()['reverse_charge'] ?? '') === '1'),
            'vat_exempted'    => (float) ($order->getBilling()['vat_exempted'] ?? 0),
            'items'           => $order->getItems(),
            'subtotal'        => $order->getSubtotal(),
            'shipping'        => $order->getShipping(),
            'tax'             => $order->getTax(),
            'tax_regime'      => $taxRegime,
            'tax_rate'        => $taxRate,
            'tax_zero_reason' => $taxZeroReason,
            'tax_country'     => $billingCountry,
            'discount'        => $order->getDiscount(),
            'total'           => $order->getTotal(),
            'refunds'         => $refunds,
            'refunded_total'  => round($refundedTotal, 2),
            'net_paid'        => round(max(0.0, $order->getTotal() - $refundedTotal), 2),
        ];
    }

    /** @return array{regime:string,rate:float,zero_reason:string} */
    private function resolveTaxPolicyForCountry(string $countryCode): array
    {
        $displayMode   = ''; // not needed for invoice snapshot
        $legacyRate    = (string) ($this->settings->get('tax_rate', '19') ?? '19');
        $globalRateRaw = (string) ($this->settings->get('tax_default_rate', $legacyRate) ?? $legacyRate);
        $globalRate    = max(0.0, (float) str_replace(',', '.', $globalRateRaw));

        $companyCountry = strtoupper(trim((string) ($this->settings->get('shop_country', '') ?? '')));

        if ($countryCode !== '') {
            $countryTax = $this->countryTaxRates->findByCountry($countryCode);

            if ($countryTax !== null) {
                $regime = $countryTax->getRegime();
                if ($regime === 'normal_vat') {
                    return [
                        'regime'      => 'normal_vat',
                        'rate'        => $countryTax->getRate() ?? $globalRate,
                        'zero_reason' => '',
                    ];
                }
                $zeroReason = trim($countryTax->getZeroReason() ?? '');
                if ($zeroReason === '') {
                    $zeroReason = 'No tax applied (0%).';
                }
                return [
                    'regime'      => 'no_tax',
                    'rate'        => 0.0,
                    'zero_reason' => $zeroReason,
                ];
            }

            $fallback = $this->countryTaxRates->findFallback();
            if ($fallback !== null) {
                $fbRegime = $fallback->getRegime();
                if ($fbRegime === 'use_global') {
                    $countryRate = $this->countryTaxRates->findByCountry($companyCountry);
                    if ($countryRate !== null && $countryRate->getRegime() === 'normal_vat') {
                        return [
                            'regime'      => 'normal_vat',
                            'rate'        => $countryRate->getRate() ?? $globalRate,
                            'zero_reason' => '',
                        ];
                    }
                    return $this->buildOrderGlobalTaxPolicy($globalRate);
                }
                if ($fbRegime === 'normal_vat') {
                    return [
                        'regime'      => 'normal_vat',
                        'rate'        => $fallback->getRate() ?? $globalRate,
                        'zero_reason' => '',
                    ];
                }
                $zeroReason = trim($fallback->getZeroReason() ?? '');
                if ($zeroReason === '') {
                    $zeroReason = 'No tax applied (0%).';
                }
                return [
                    'regime'      => 'no_tax',
                    'rate'        => 0.0,
                    'zero_reason' => $zeroReason,
                ];
            }
        }

        return $this->buildOrderGlobalTaxPolicy($globalRate);
    }

    private function buildOrderGlobalTaxPolicy(float $globalRate): array
    {
        $regime = (string) ($this->settings->get('tax_regime', 'normal_vat') ?? 'normal_vat');
        if (in_array($regime, ['kleinunternehmer', 'vat_exempt'], true)) {
            $regime = 'no_tax';
        }
        if (!in_array($regime, ['normal_vat', 'no_tax'], true)) {
            $regime = 'normal_vat';
        }

        $rate = $regime === 'normal_vat' ? $globalRate : 0.0;

        $zeroReason = trim((string) ($this->settings->get('tax_zero_reason_default', '') ?? ''));
        if ($regime === 'no_tax' && $zeroReason === '') {
            $zeroReason = 'No tax applied (0%).';
        }

        return [
            'regime'      => $regime,
            'rate'        => $rate,
            'zero_reason' => $zeroReason,
        ];
    }

    /**
     * @param array<int, OrderLog> $logs
     * @return array<int,array{amount:float,currency:string,refund_id:?string,created_at:string,note:string}>
     */
    private function collectRefundLinesFromLogs(array $logs, string $currency): array
    {
        $lines = [];
        foreach ($logs as $log) {
            if ($log->getEvent() !== 'payment_refunded') {
                continue;
            }
            $note = (string) ($log->getNote() ?? '');
            if (preg_match('/:\s*([0-9]+(?:\.[0-9]{1,2})?)\s+([A-Z]{3})/', $note, $amountMatch) !== 1) {
                continue;
            }

            $refundId = null;
            if (preg_match(self::REFUND_ID_PATTERN, $note, $refundIdMatch) === 1) {
                $refundId = $refundIdMatch[1];
            }

            $lineCurrency = strtoupper($amountMatch[2]);
            if ($lineCurrency !== strtoupper($currency)) {
                continue;
            }

            $lines[] = [
                'amount'     => (float) $amountMatch[1],
                'currency'   => $lineCurrency,
                'refund_id'  => $refundId,
                'created_at' => $log->getCreatedAt()->format('Y-m-d H:i:s'),
                'note'       => $note,
            ];
        }

        return $lines;
    }

    /**
     * @return array{status:string,refund_id:string}
     */
    private function performGatewayRefund(Order $order, float $refundAmount, string $adminNote): array
    {
        $paymentMethod = (string) ($order->getPaymentMethod() ?? '');
        $txId          = trim((string) ($order->getTransactionId() ?? ''));
        if ($txId === '') {
            throw new \RuntimeException('Missing transaction ID on this order.');
        }

        $note     = $adminNote !== '' ? $adminNote : ('Refund approved for order #' . $order->getOrderNumber());
        $currency = (string) $order->getCurrency();

        return match ($paymentMethod) {
            'paypal' => $this->refundPayPal($order, $txId, $refundAmount, $currency, $note),
            'stripe' => str_starts_with($txId, 'sub_')
                ? ($this->stripeGateway?->refundBySubscription($txId, $refundAmount, $currency, $note)
                    ?? throw new \RuntimeException('Stripe gateway is not configured.'))
                : ($this->stripeGateway?->refundPaymentIntent($txId, $refundAmount, $currency, $note)
                    ?? throw new \RuntimeException('Stripe gateway is not configured.')),
            'mollie' => $this->mollieGateway?->refundPayment($txId, $refundAmount, $currency, $note)
                ?? throw new \RuntimeException('Mollie gateway is not configured.'),
            'twocheckout' => $this->twoCheckoutGateway?->refundOrder($txId, $refundAmount, $currency, $note)
                ?? throw new \RuntimeException('2Checkout gateway is not configured.'),
            'checkoutcom' => $this->checkoutComGateway?->refundPayment($txId, $refundAmount, $currency, $note)
                ?? throw new \RuntimeException('Checkout.com gateway is not configured.'),
            default => throw new \RuntimeException('Unsupported payment method for automatic refund.'),
        };
    }

    /** @return array{status:string,refund_id:string} */
    private function refundPayPal(Order $order, string $txId, float $amount, string $currency, string $note): array
    {
        $gateway     = $this->paypalGateway ?? throw new \RuntimeException('PayPal gateway is not configured.');
        $agreementId = (string) ($order->getSubscriptionId() ?? '');

        // One-time memberships are paid with a normal capture.
        if ($order->getOrderType() !== 'subscription' || $agreementId === '' || str_starts_with($agreementId, 'LIFETIME-')) {
            if (str_starts_with($txId, 'LIFETIME-')) {
                $txId = (string) ($gateway->getOrderStatus(substr($txId, 9))['transaction_id'] ?? '');
            }

            return $gateway->refundCapture($txId, $amount, $currency, $note);
        }

        $refunds = $this->collectRefundLinesFromLogs($this->orderLogs->findByOrderId((int) $order->getId()), $currency);

        return $gateway->refundAgreementPayment(
            $txId,
            $agreementId,
            (float) $order->getTotal(),
            $order->getPaidAt(),
            $amount,
            $currency,
            $note,
            array_sum(array_column($refunds, 'amount')),
        );
    }

    private function downloadGrantBelongsToOrder(int $orderId, int $grantId): bool
    {
        if ($this->downloadRepo === null) {
            return false;
        }
        foreach ($this->downloadRepo->findGrantsByOrderId($orderId) as $grant) {
            if ((int) ($grant['id'] ?? 0) === $grantId) {
                return true;
            }
        }

        return false;
    }

    /** POST /admin/orders/{id}/downloads/{dlId}/revoke */
    public function revokeDownload(Request $request, Response $response, array $args): Response
    {
        if ($this->downloadRepo === null) {
            return $response->withStatus(503);
        }
        $orderId = (int) ($args['id'] ?? 0);
        $grantId = (int) ($args['dlId'] ?? 0);
        if (!$this->downloadGrantBelongsToOrder($orderId, $grantId)) {
            $this->session->flash('error', $this->translator->get('Download link not found for this order.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }
        $body   = (array) $request->getParsedBody();
        $action = (string) ($body['action'] ?? 'revoke');
        $this->downloadRepo->setRevoked($grantId, $action !== 'unrevoke');

        $this->session->flash('success', $action === 'unrevoke' ? $this->translator->get('Download link restored.') : $this->translator->get('Download link revoked.'));
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /** POST /admin/orders/{id}/downloads/{dlId}/regenerate */
    public function regenerateDownloadToken(Request $request, Response $response, array $args): Response
    {
        if ($this->downloadRepo === null) {
            return $response->withStatus(503);
        }
        $orderId = (int) ($args['id'] ?? 0);
        $grantId = (int) ($args['dlId'] ?? 0);
        if (!$this->downloadGrantBelongsToOrder($orderId, $grantId)) {
            $this->session->flash('error', $this->translator->get('Download link not found for this order.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }
        $this->downloadRepo->regenerateToken($grantId);

        $this->session->flash('success', $this->translator->get('Download token regenerated and count reset.'));
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /** POST /admin/orders/{id}/downloads/{dlId}/update-meta */
    public function updateDownloadMeta(Request $request, Response $response, array $args): Response
    {
        if ($this->downloadRepo === null) {
            return $response->withStatus(503);
        }
        $orderId = (int) ($args['id'] ?? 0);
        $grantId = (int) ($args['dlId'] ?? 0);
        if (!$this->downloadGrantBelongsToOrder($orderId, $grantId)) {
            $this->session->flash('error', $this->translator->get('Download link not found for this order.'));
            return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
        }
        $body   = (array) $request->getParsedBody();
        $count  = max(0, (int) ($body['download_count'] ?? 0));
        $limit  = max(0, (int) ($body['download_limit'] ?? 0));
        $expiry = trim((string) (is_scalar($body['expires_at'] ?? null) ? $body['expires_at'] : ''));
        if ($expiry !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $expiry);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                $this->session->flash('error', $this->translator->get('Enter a valid expiry date.'));
                return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
            }
            $expiry = $parsed->format('Y-m-d');
        }
        $this->downloadRepo->updateDownloadMeta($grantId, $count, $limit, $expiry !== '' ? $expiry : null);

        $this->session->flash('success', $this->translator->get('Download meta updated.'));
        return $response->withHeader('Location', admin_url('/orders/' . $args['id']))->withStatus(302);
    }

    /**
     * Build cache key parts when a server-side search/filter is active.
     * Returns null for unfiltered views (handled client-side).
     *
     * @return array<string, mixed>|null
     */
    private function orderSearchKeyParts(array $filters, Pagination $pagination): ?array
    {
        $search     = trim($filters['search'] ?? '');
        $status     = $filters['status']      ?? '';
        $coupon     = $filters['coupon_code'] ?? '';
        $withdrawal = !empty($filters['withdrawal']) ? '1' : '';
        if ($search === '' && $status === '' && $coupon === '' && $withdrawal === '') {
            return null;
        }
        return [
            'search'     => $search,
            'status'     => $status,
            'coupon'     => $coupon,
            'withdrawal' => $withdrawal,
            'from'       => $filters['from']       ?? '',
            'to'         => $filters['to']         ?? '',
            'product'    => $filters['product_id'] ?? '',
            'business'   => $filters['business']   ?? '',
            'sort'       => $pagination->sortBy    ?? '',
            'dir'        => $pagination->sortDir   ?? 'desc',
            'page'       => $pagination->page,
            'perPage'    => $pagination->perPage,
        ];
    }
}
