<?php

declare(strict_types=1);

namespace CawlPayment\Controller\Front;

use CawlPayment\CawlPayment;
use CawlPayment\Model\CawlTransactionQuery;
use CawlPayment\Service\CawlApiService;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Thelia\Controller\Front\BaseFrontController;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatusQuery;
use Thelia\Tools\URL;

/**
 * Frontend payment controller for CAWL Payment
 */
class PaymentController extends BaseFrontController
{
    private EventDispatcherInterface $dispatcher;
    private CawlApiService $apiService;

    public function __construct(
        EventDispatcherInterface $dispatcher,
        CawlApiService $apiService
    ) {
        $this->dispatcher = $dispatcher;
        $this->apiService = $apiService;
    }
    #[Route(path: '/cawlpayment/pay/{orderId}/{methodCode}', name: 'cawlpayment.front.pay', requirements: ['orderId' => '\d+', 'methodCode' => '[a-z0-9_]+'], methods: ['GET', 'POST'])]
    public function payAction(Request $request, int $orderId, string $methodCode): Response
    {
        // Get order
        $order = OrderQuery::create()->findPk($orderId);

        if (!$order) {
            return $this->pageNotFound();
        }

        // Verify order belongs to current customer
        $customer = $this->getSecurityContext()->getCustomerUser();
        if (!$customer || $order->getCustomerId() !== $customer->getId()) {
            return $this->pageNotFound();
        }

        // Verify this is our payment module
        $module = new CawlPayment();
        if ($order->getPaymentModuleId() !== $module->getModuleModel()->getId()) {
            return $this->pageNotFound();
        }

        // Verify payment method is enabled
        if (!$module->isPaymentMethodEnabled($methodCode)) {
            return new RedirectResponse(
                $this->getFailureUrl($orderId, 'Invalid payment method')
            );
        }

        try {
            // Create API service
            $apiService = $this->apiService;

            // Build return URLs
            $baseUrl = URL::getInstance()->absoluteUrl('');
            $returnUrl = $baseUrl . '/cawlpayment/success?order_id=' . $orderId;
            $webhookUrl = $baseUrl . '/cawlpayment/webhook';

            // Create hosted checkout
            $response = $apiService->createHostedCheckout($order, $methodCode, $returnUrl, $webhookUrl);

            if (!isset($response['hostedCheckoutId']) || !isset($response['RETURNMAC'])) {
                throw new \Exception('Invalid response from CAWL API');
            }

            // Build checkout URL and redirect
            $checkoutUrl = $apiService->getCheckoutUrl($response['hostedCheckoutId'], $response['RETURNMAC']);

            return new RedirectResponse($checkoutUrl);

        } catch (\Exception $e) {
            // Log error using Thelia logger
            \Thelia\Log\Tlog::getInstance()->error('[CawlPayment] Payment initiation error: ' . $e->getMessage());

            // Redirect to failure page with generic error message (don't expose internal details)
            return new RedirectResponse(
                $this->getFailureUrl($orderId, 'Payment initialization failed')
            );
        }
    }

    #[Route(path: '/cawlpayment/success', name: 'cawlpayment.front.success', methods: ['GET'])]
    public function successAction(Request $request): Response
    {
        $orderId = $request->query->get('order_id');
        $hostedCheckoutId = $request->query->get('hostedCheckoutId');

        if (!$orderId) {
            return $this->pageNotFound();
        }

        $order = OrderQuery::create()->findPk($orderId);
        if (!$order) {
            return $this->pageNotFound();
        }

        // Verify order belongs to current customer
        $customer = $this->getSecurityContext()->getCustomerUser();
        if (!$customer || $order->getCustomerId() !== $customer->getId()) {
            \Thelia\Log\Tlog::getInstance()->warning(
                '[CawlPayment] Unauthorized access attempt to success page for order #' . $orderId .
                ' by customer ' . ($customer ? $customer->getId() : 'anonymous')
            );
            return $this->pageNotFound();
        }

        // Verify this is our payment module
        $module = new CawlPayment();
        if ($order->getPaymentModuleId() !== $module->getModuleModel()->getId()) {
            return $this->pageNotFound();
        }

        // Find hosted checkout ID from transaction
        $transaction = CawlTransactionQuery::create()
            ->filterByOrderId($orderId)
            ->orderByCreatedAt('desc')
            ->findOne();

        // Deliberately NOT wrapped in a try/catch covering the whole method: the two
        // fallible steps (status call, order confirmation) are guarded individually
        // below, while the redirect decision stays unguarded. A blanket catch here
        // used to turn any error - including a plain bug - into the confirmation
        // page, reporting a rejected payment as accepted.
        $statusResponse = null;
        if ($transaction && $transaction->getHostedCheckoutId()) {
            $statusResponse = $this->fetchHostedCheckoutStatus($transaction->getHostedCheckoutId(), (int) $orderId);
        }

        if (!empty($statusResponse['success'])) {
            // Payment captured/paid: confirm and send to the order confirmation page.
            if (!empty($statusResponse['isPaid'])) {
                // Defense in depth: only confirm when the paid amount/currency
                // match the order total.
                if ($this->apiService->amountMatchesOrder(
                    $order,
                    $statusResponse['paidAmount'] ?? null,
                    $statusResponse['paidCurrency'] ?? null
                )) {
                    // Update order status to PAID
                    $this->confirmPaymentOrLog($order, $statusResponse['paymentId'] ?? $transaction?->getTransactionRef(), (int) $orderId);
                } else {
                    \Thelia\Log\Tlog::getInstance()->error(sprintf(
                        '[CawlPayment] SECURITY: amount/currency mismatch on return for order #%d - not confirming, webhook will handle',
                        $orderId
                    ));
                }

                return new RedirectResponse(
                    // flexy has no legacy "order-placed" template; use its confirmation route.
                    URL::getInstance()->absoluteUrl('/checkout/confirm')
                );
            }

            // Not paid: a definitive failure (rejected/cancelled) or an
            // abandoned checkout (no payment created) sends the customer to
            // the order failure page. Anything else is still in progress and
            // will be finalized by the webhook.
            $paymentStatus = $statusResponse['paymentStatus'] ?? null;
            if ($paymentStatus === null || $this->apiService->isFailureStatus($paymentStatus)) {
                return new RedirectResponse(
                    $this->getFailureUrl($orderId, 'Payment failed')
                );
            }
        }

        // Payment still pending, or status could not be determined: show the
        // confirmation page; the webhook will finalize the status.
        return new RedirectResponse(
            // flexy has no legacy "order-placed" template; use its confirmation route.
            URL::getInstance()->absoluteUrl('/checkout/confirm')
        );
    }

    /**
     * Payment status for a hosted checkout, or null when it could not be obtained.
     *
     * CawlApiService already reports API errors as ['success' => false], so this
     * only guards against an exception escaping the SDK. A null result is treated
     * by the caller as "state unknown": the customer sees the confirmation page and
     * the webhook finalizes the order.
     */
    private function fetchHostedCheckoutStatus(string $hostedCheckoutId, int $orderId): ?array
    {
        try {
            return $this->apiService->getHostedCheckoutStatus($hostedCheckoutId);
        } catch (\Exception $e) {
            \Thelia\Log\Tlog::getInstance()->error(sprintf(
                '[CawlPayment] Could not read hosted checkout %s status for order #%d - webhook will finalize: %s: %s at %s:%d',
                $hostedCheckoutId,
                $orderId,
                $e::class,
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));

            return null;
        }
    }

    /**
     * Confirm a verified-paid order, logging instead of failing when the status
     * update cannot be applied.
     *
     * The money has been captured at this point, so a failure here must not break
     * the customer's return: it is logged as critical and the webhook retries the
     * status update.
     */
    private function confirmPaymentOrLog($order, ?string $transactionRef, int $orderId): void
    {
        try {
            $this->confirmPayment($order, $transactionRef);
        } catch (\Exception $e) {
            \Thelia\Log\Tlog::getInstance()->critical(sprintf(
                '[CawlPayment] Paid order #%d could not be marked as paid on return - webhook will retry: %s: %s at %s:%d',
                $orderId,
                $e::class,
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
        }
    }

    #[Route(path: '/cawlpayment/failure', name: 'cawlpayment.front.failure', methods: ['GET'])]
    public function failureAction(Request $request): Response
    {
        $orderId = $request->query->get('order_id');
        $message = $request->query->get('message', 'Payment failed');

        if (!$orderId) {
            return $this->pageNotFound();
        }

        $order = OrderQuery::create()->findPk($orderId);
        if (!$order) {
            return $this->pageNotFound();
        }

        // Verify order belongs to current customer
        $customer = $this->getSecurityContext()->getCustomerUser();
        if (!$customer || $order->getCustomerId() !== $customer->getId()) {
            \Thelia\Log\Tlog::getInstance()->warning(
                '[CawlPayment] Unauthorized access attempt to failure page for order #' . $orderId .
                ' by customer ' . ($customer ? $customer->getId() : 'anonymous')
            );
            return $this->pageNotFound();
        }

        // Verify this is our payment module
        $module = new CawlPayment();
        if ($order->getPaymentModuleId() !== $module->getModuleModel()->getId()) {
            return $this->pageNotFound();
        }

        return new RedirectResponse(
            $this->getFailureUrl($orderId, $message)
        );
    }

    #[Route(path: '/cawlpayment/cancel', name: 'cawlpayment.front.cancel', methods: ['GET'])]
    public function cancelAction(Request $request): Response
    {
        $orderId = $request->query->get('order_id');

        if (!$orderId) {
            return $this->pageNotFound();
        }

        $order = OrderQuery::create()->findPk($orderId);
        if (!$order) {
            return $this->pageNotFound();
        }

        // Verify order belongs to current customer
        $customer = $this->getSecurityContext()->getCustomerUser();
        if (!$customer || $order->getCustomerId() !== $customer->getId()) {
            \Thelia\Log\Tlog::getInstance()->warning(
                '[CawlPayment] Unauthorized access attempt to cancel page for order #' . $orderId .
                ' by customer ' . ($customer ? $customer->getId() : 'anonymous')
            );
            return $this->pageNotFound();
        }

        // Verify this is our payment module
        $module = new CawlPayment();
        if ($order->getPaymentModuleId() !== $module->getModuleModel()->getId()) {
            return $this->pageNotFound();
        }

        return new RedirectResponse(
            $this->getFailureUrl($orderId, 'Payment cancelled')
        );
    }

    #[Route(path: '/cawlpayment/status/{hostedCheckoutId}', name: 'cawlpayment.front.status', requirements: ['hostedCheckoutId' => '[a-zA-Z0-9_-]+'], methods: ['GET'])]
    public function statusAction(Request $request, string $hostedCheckoutId): JsonResponse
    {
        // Verify customer is authenticated
        $customer = $this->getSecurityContext()->getCustomerUser();
        if (!$customer) {
            return new JsonResponse(['success' => false, 'error' => 'Unauthorized'], 401);
        }

        // Verify the hosted checkout belongs to the current customer
        $transaction = CawlTransactionQuery::create()
            ->filterByHostedCheckoutId($hostedCheckoutId)
            ->findOne();

        if (!$transaction) {
            return new JsonResponse(['success' => false, 'error' => 'Not found'], 404);
        }

        $order = OrderQuery::create()->findPk($transaction->getOrderId());
        if (!$order || $order->getCustomerId() !== $customer->getId()) {
            \Thelia\Log\Tlog::getInstance()->warning(
                '[CawlPayment] Unauthorized status check for checkout ' . $hostedCheckoutId .
                ' by customer ' . $customer->getId()
            );
            return new JsonResponse(['success' => false, 'error' => 'Not found'], 404);
        }

        try {
            $apiService = $this->apiService;

            $status = $apiService->getHostedCheckoutStatus($hostedCheckoutId);

            return new JsonResponse([
                'success' => true,
                'status' => $status['status'] ?? 'unknown',
                'is_paid' => isset($status['status']) && $apiService->isSuccessStatus($status['status']),
            ]);

        } catch (\Exception $e) {
            return new JsonResponse([
                'success' => false,
                'error' => 'Payment status check failed',
            ], 500);
        }
    }

    /**
     * Absolute URL of the order failure page, built from the flexy checkout route
     * rather than a hardcoded path so the order_id / message parameters always
     * match what the template expects.
     *
     * The main router is targeted explicitly: BaseFrontController defaults to
     * 'router.front', which is built from the legacy Front module routing file and
     * knows nothing about the flexy bundle routes — generating 'checkout_failed'
     * there throws, and inside successAction() that exception would be swallowed by
     * the catch block and silently send a failed payment to the confirmation page.
     * Thelia\Module\AbstractPaymentModule::getPaymentFailurePageUrl() resolves the
     * same route the same way.
     */
    private function getFailureUrl(int|string $orderId, string $message): string
    {
        return $this->getRouteFromRouter(
            'router',
            'checkout_failed',
            ['order_id' => $orderId, 'message' => $message],
            UrlGeneratorInterface::ABSOLUTE_URL
        );
    }

    /**
     * Confirm payment and update order status
     */
    private function confirmPayment($order, ?string $transactionRef = null): void
    {
        // Get paid status
        $paidStatus = OrderStatusQuery::getPaidStatus();

        if (!$paidStatus) {
            throw new \Exception('Paid order status not found');
        }

        // Update order status using the injected dispatcher
        $event = new OrderEvent($order);
        $event->setStatus($paidStatus->getId());
        $this->dispatcher->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);

        // Save transaction reference if provided
        if ($transactionRef) {
            $order->setTransactionRef($transactionRef);
            $order->save();
        }
    }

    /**
     * Return URL called by Worldline after a test hosted checkout (cawlpayment:test-transaction command).
     *
     * Returning 200 is enough to close the hosted checkout session properly.
     * The JSON body shows the payment status for debugging purposes.
     */
    #[Route(path: '/cawlpayment/test-return', name: 'cawlpayment.front.test_return', methods: ['GET'])]
    public function testReturnAction(Request $request): JsonResponse
    {
        $hostedCheckoutId = $request->query->get('hostedCheckoutId', '');

        if (empty($hostedCheckoutId)) {
            \Thelia\Log\Tlog::getInstance()->warning('[CawlPayment][test-return] Callback reçu sans hostedCheckoutId');

            return new JsonResponse(['success' => false, 'error' => 'Missing hostedCheckoutId'], 400);
        }

        try {
            $status = $this->apiService->getHostedCheckoutStatus($hostedCheckoutId);

            $isPaid = $status['isPaid'] ?? false;
            $logLine = sprintf(
                '[CawlPayment][test-return] hostedCheckoutId=%s | status=%s | paymentStatus=%s | statusCode=%s | isPaid=%s | paymentId=%s',
                $hostedCheckoutId,
                $status['status'] ?? 'n/a',
                $status['paymentStatus'] ?? 'n/a',
                $status['statusCode'] ?? 'n/a',
                $isPaid ? 'oui' : 'non',
                $status['paymentId'] ?? 'n/a'
            );

            // error() used intentionally: Tlog default level is ERROR, info/warning are silently dropped.
            \Thelia\Log\Tlog::getInstance()->error($logLine);

            return new JsonResponse([
                'success' => true,
                'hostedCheckoutId' => $hostedCheckoutId,
                'status' => $status,
            ]);
        } catch (\Throwable $e) {
            \Thelia\Log\Tlog::getInstance()->error(
                sprintf('[CawlPayment][test-return] Erreur pour hostedCheckoutId=%s : %s', $hostedCheckoutId, $e->getMessage())
            );

            return new JsonResponse([
                'success' => false,
                'hostedCheckoutId' => $hostedCheckoutId,
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
