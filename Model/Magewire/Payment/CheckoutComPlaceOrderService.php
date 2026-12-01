<?php
/**
 * @copyright Copyright (c) 2024 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Magewire\Payment;

use Checkout\CheckoutApiException;
use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger;
use Psr\Log\LoggerInterface;
use Throwable;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use CheckoutCom\Magento2\Model\Service\MethodHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderStatusHandlerService;
use CheckoutCom\Magento2\Model\Service\PaymentErrorHandlerService;
use CheckoutCom\Magento2\Model\Service\QuoteHandlerService;
use Hyva\Checkout\Model\Magewire\Payment\AbstractOrderData;
use Hyva\Checkout\Model\Magewire\Payment\AbstractPlaceOrderService;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComApm;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComApplePay;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComCard;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComGooglePay;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComVault;
use Magebit\CheckoutComPayment\Model\Apm\ApmDataValidator;
use Magebit\CheckoutComPayment\Model\Apm\MbWayAvailability;
use Magebit\CheckoutComPayment\Model\Apm\MbWayPaymentRequest;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptContext;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptInProgressException;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptLeaseLostException;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptReconciler;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magebit\CheckoutComPayment\Model\Attempt\FailedAttemptCleaner;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;
use Magebit\CheckoutComPayment\Model\Attempt\QuotePlacementGuard;
use Magebit\CheckoutComPayment\Model\Payment\GatewayAmount;
use Magebit\CheckoutComPayment\Model\Session\PaymentAttempt;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

class CheckoutComPlaceOrderService extends AbstractPlaceOrderService
{
    /**
     * HTTP statuses of a payment request the gateway may still have processed (timeout, idempotency conflict)
     */
    private const AMBIGUOUS_HTTP_STATUSES = [408, 409];

    /**
     * @var string
     */
    private string $urlRedirect = parent::REDIRECT_PATH;

    /**
     * @var string|null
     */
    private ?string $errorMessage = null;

    /**
     * @var bool
     */
    private bool $disableRedirect = false;

    /**
     * The attempt of the current place-order call, once its payment request was started
     *
     * @var array|null
     */
    private ?array $attempt = null;

    /**
     * Payment status the gateway returned when it accepted the payment of the current attempt
     *
     * @var string
     */
    private string $acceptedStatus = '';

    /**
     * Whether money may be involved, so the generic failed-payment cleanup must not run: the attempt's own
     * state (hold, reversal, reconciliation) decides what happens to its order and cart
     *
     * @var bool
     */
    private bool $keepOnHold = false;

    /**
     * Whether the payment request of the current attempt was started (it may have reached the gateway)
     *
     * @var bool
     */
    private bool $paymentSent = false;

    /**
     * Owner token of the current place-order call: it owns its attempt until it ends
     *
     * @var string
     */
    private string $ownerToken = '';

    /**
     * @param StoreManagerInterface $storeManager
     * @param ScopeConfigInterface $scopeConfig
     * @param QuoteHandlerService $quoteHandler
     * @param OrderHandlerService $orderHandler
     * @param OrderStatusHandlerService $orderStatusHandler
     * @param MethodHandlerService $methodHandler
     * @param ApiHandlerService $apiHandler
     * @param PaymentErrorHandlerService $paymentErrorHandler
     * @param Utilities $utilities
     * @param Logger $logger
     * @param LoggerInterface $psrLogger
     * @param Session $session
     * @param OrderRepositoryInterface $orderRepository
     * @param JsonSerializer $json
     * @param Config $config
     * @param CartManagementInterface $cartManagement
     * @param ApmDataValidator $apmDataValidator
     * @param PaymentAttempt $paymentAttempt
     * @param AttemptStore $attemptStore
     * @param AttemptReconciler $attemptReconciler
     * @param FailedAttemptCleaner $failedAttemptCleaner
     * @param MbWayPaymentRequest $mbWayPaymentRequest
     * @param QuotePlacementGuard $placementGuard
     * @param AttemptContext $attemptContext
     * @param GatewayAmount $gatewayAmount
     * @param MbWayAvailability $mbWayAvailability
     * @param AbstractOrderData|null $orderData
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly QuoteHandlerService $quoteHandler,
        private readonly OrderHandlerService $orderHandler,
        private readonly OrderStatusHandlerService $orderStatusHandler,
        private readonly MethodHandlerService $methodHandler,
        private readonly ApiHandlerService $apiHandler,
        private readonly PaymentErrorHandlerService $paymentErrorHandler,
        private readonly Utilities $utilities,
        private readonly Logger $logger,
        private readonly LoggerInterface $psrLogger,
        private readonly Session $session,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly JsonSerializer $json,
        private readonly Config $config,
        CartManagementInterface $cartManagement,
        private readonly ApmDataValidator $apmDataValidator,
        private readonly PaymentAttempt $paymentAttempt,
        private readonly AttemptStore $attemptStore,
        private readonly AttemptReconciler $attemptReconciler,
        private readonly FailedAttemptCleaner $failedAttemptCleaner,
        private readonly MbWayPaymentRequest $mbWayPaymentRequest,
        private readonly QuotePlacementGuard $placementGuard,
        private readonly AttemptContext $attemptContext,
        private readonly GatewayAmount $gatewayAmount,
        private readonly MbWayAvailability $mbWayAvailability,
        AbstractOrderData $orderData = null
    ) {
        parent::__construct($cartManagement, $orderData);
    }

    /**
     * Place order taking data from the session
     *
     * The logic is based on \CheckoutCom\Magento2\Controller\Payment\PlaceOrder::execute
     *
     * Returns the entity id of the placed order. Any failure is thrown as a LocalizedException carrying the
     * message for the shopper, which is how Hyva Checkout's place-order processor expects a failed placement.
     *
     * Every entry point of this module that places a Checkout.com order (Hyvä's place-order call, the wallet
     * components, the express endpoint) comes through here. The whole placement runs under Magento's cart lock for
     * the quote, after the quote was read again from the database (QuotePlacementGuard). The quote is then claimed
     * with an attempt (AttemptStore) before an order number is reserved or an order is created; the attempt holds the
     * quote until its outcome is known, and for good once it produced the order. This request owns the attempt (a
     * lease) until it ends: no webhook, status page or cron acts on it meanwhile.
     *
     * @param Quote $quote
     * @return int the order entity id
     * @throws LocalizedException when the order could not be placed or the payment failed
     */
    public function placeOrder(Quote $quote): int
    {
        $this->urlRedirect = parent::REDIRECT_PATH;
        $this->errorMessage = null;
        $this->attempt = null;
        $this->acceptedStatus = '';
        $this->keepOnHold = false;
        $this->paymentSent = false;
        $this->ownerToken = '';

        $method = (string)$quote->getPayment()->getMethod();
        $data = $this->getPaymentData($method);

        if ($data === null) {
            // Not a Checkout.com method this service can pay with, or no valid alternative payment selected
            $this->refuse(__('The selected payment method is not available.'));
        }

        if ($this->isEmptyCardToken($data)) {
            $this->refuse(__('Please enter valid card details.'));
        }

        // The exact APM data sent to Checkout.com must be complete and valid before any order is reserved
        $apmError = $method === 'checkoutcom_apm'
            ? $this->apmDataValidator->validate((string)$data['source'], $data)
            : null;

        if ($apmError !== null) {
            $this->refuse($apmError);
        }

        if (($data['source'] ?? null) === 'mbway'
            && (string)$quote->getQuoteCurrencyCode() !== MbWayPaymentRequest::CURRENCY
        ) {
            $this->refuse(__('MB WAY is only available for payments in euro.'));
        }

        if (($data['source'] ?? null) === 'mbway' && !$this->mbWayAvailability->isAvailable($quote)) {
            $this->refuse(__('The selected payment method is not available.'));
        }

        try {
            return $this->placementGuard->run($quote, fn () => $this->placeClaimedQuote($quote, $data));
        } catch (LocalizedException $e) {
            $this->errorMessage = $e->getMessage();

            throw $e;
        }
    }

    /**
     * Claim the quote with an attempt and place it; runs under the quote's cart lock
     *
     * @param Quote $quote
     * @param array $data
     * @return int the order entity id
     * @throws LocalizedException
     */
    private function placeClaimedQuote(Quote $quote, array $data): int
    {
        // A previous payment for this cart is not settled, or it already produced the order: never take another one
        $this->assertNoPaymentInProgress($quote);

        $this->ownerToken = bin2hex(random_bytes(16));

        try {
            $this->attempt = $this->attemptStore->start(
                (int)$quote->getId(),
                (int)$quote->getStoreId(),
                (string)$data['methodId'],
                isset($data['source']) ? (string)$data['source'] : null,
                $this->ownerToken
            );
        } catch (AttemptInProgressException) {
            // Another request claimed this cart in the meantime
            $this->refuse($this->getHoldMessage(['state' => AttemptStore::STATE_REQUESTED, 'reference' => '']));
        }

        try {
            return $this->placeAttempt($quote, $data);
        } finally {
            try {
                $this->attemptStore->releaseLease((int)$this->attempt['attempt_id'], $this->ownerToken);
            } catch (Throwable $e) {
                // The lease then simply expires
                $this->psrLogger->error('Checkout.com: payment attempt lease could not be released', [
                    'attempt_id' => $this->attempt['attempt_id'],
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Reserve the order number or create the order, request the payment and complete the order
     *
     * @param Quote $quote
     * @param array $data
     * @return int the order entity id
     * @throws LocalizedException
     */
    private function placeAttempt(Quote $quote, array $data): int
    {
        $order = null;
        $failure = null;

        try {
            $paymentFirst = $this->config->isPaymentWithPaymentFirst();
            $orderFirst = $this->config->isPaymentWithOrderFirst();

            // Reserve an order number
            $reservedOrderId = $paymentFirst ? $this->quoteHandler->getReference($quote) : null;

            // Create order if it is needed before payment
            $order = $orderFirst ? $this->orderHandler->setMethodId($data['methodId'])->handleOrder($quote) : null;

            if (($paymentFirst && $this->quoteHandler->isQuote($quote) && $reservedOrderId !== null)
                || ($orderFirst && $this->orderHandler->isOrder($order))
            ) {
                $placedOrder = $this->processPayment($quote, $order, $data, (string)$reservedOrderId, $failure);

                if ($placedOrder !== null) {
                    return (int)$placedOrder->getEntityId();
                }
            } else {
                $failure = __('The order could not be processed.');
            }
        } catch (AttemptLeaseLostException) {
            // Another request took the attempt over (this one ran past its lease): it decides what happens now
            $this->keepOnHold = true;
            $this->attempt = $this->attemptStore->get((int)$this->attempt['attempt_id']) ?? $this->attempt;
            $failure = $this->getHoldMessage($this->attempt) ?? __('The transaction could not be processed.');
        } catch (Throwable $e) {
            $failure = __('The transaction could not be processed. It is highly likely that the used card has issues, or that the given shipping or billing details contain problematic data.');
            if (isset($e->error_details)) {
                $this->logger->write("Checkout.com API error: " . json_encode($e->error_details ?? []));
            }
            $this->logger->write($e->getMessage());

            if ($this->attempt['state'] === AttemptStore::STATE_ACCEPTED) {
                // Never leave a payment taken without an order: give it back, or keep it on hold
                $failure = $this->handleFailureAfterAcceptance($quote, $order, $e);
            } elseif ($this->paymentSent && AttemptStore::isHolding($this->attempt)) {
                // Failed while the payment's outcome was not recorded yet: keep the cart on hold until the
                // reconciler has looked the payment up
                $this->keepOnHold = true;
                $failure = $this->getHoldMessage($this->attempt) ?? $failure;
            }
        }

        $this->logger->write((string)$failure);

        if (!$this->keepOnHold) {
            if (!$this->paymentSent) {
                // No payment request left this request: release the claim
                $this->setAttemptState(AttemptStore::STATE_FAILED);
            }

            $this->cleanupFailedAttempt($quote, $order, (string)$failure);
        }

        $this->refuse($failure);
    }

    /**
     * Refuse the placement while another attempt holds the quote, or once an attempt produced its order
     *
     * The holding attempt is first reconciled with the gateway (unless its own placement is still running), so a
     * hold whose outcome is now known (paid, refused, reversal confirmed) does not block the shopper any longer
     * than needed.
     *
     * @param Quote $quote
     * @return void
     * @throws LocalizedException
     */
    private function assertNoPaymentInProgress(Quote $quote): void
    {
        $open = $this->attemptStore->getOpenForQuote((int)$quote->getId());

        if ($open === null) {
            return;
        }

        if (AttemptStore::isHolding($open)) {
            $open = $this->attemptReconciler->reconcile($open);
        }

        if (AttemptStore::isHolding($open) || $open['state'] === AttemptStore::STATE_COMPLETED) {
            $this->refuse($this->getHoldMessage($open));
        }
    }

    /**
     * Request the payment and, when the gateway accepts it, complete and save the order
     *
     * @param Quote $quote
     * @param mixed $order the order created before the payment (order-first mode); set to the order created
     *                     after the payment was accepted (payment-first mode), so that a later failure sees it
     * @param array $data
     * @param string $reservedOrderId the reserved order number (payment-first mode)
     * @param Phrase|string|null $failure set to the message for the shopper when the payment is not taken
     * @return Order|null the saved order, or null when the payment was not taken
     * @throws LocalizedException|Throwable
     */
    private function processPayment(
        Quote $quote,
        &$order,
        array $data,
        string $reservedOrderId,
        Phrase|string|null &$failure
    ): ?Order {
        $paymentFirst = !$this->orderHandler->isOrder($order);

        // Init values to request payment
        $amount = (float)($paymentFirst ? $quote->getGrandTotal() : $order->getGrandTotal());
        $currency = (string)($paymentFirst ? $quote->getQuoteCurrencyCode() : $order->getOrderCurrencyCode());
        $reference = $paymentFirst ? $reservedOrderId : (string)$order->getIncrementId();

        // Record what is about to be requested, so a payment found later can be matched to this attempt
        $this->bindAttempt([
            'reference' => $reference,
            'amount_minor' => $this->gatewayAmount->toMinorUnits($amount, $quote),
            'currency' => $currency,
            'order_id' => $paymentFirst ? null : (int)$order->getEntityId(),
            'increment_id' => $paymentFirst ? null : (string)$order->getIncrementId(),
        ]);

        // Get response and success
        try {
            $this->paymentSent = true;
            $response = $this->requestPayment($quote, $data, $amount, $currency, $reference);
        } catch (Throwable $e) {
            $failure = $this->handleRequestFailure($e);

            return null;
        }

        // Logging
        $this->logger->display($response);

        // Process the response
        $storeCode = $this->storeManager->getStore()->getCode();
        $api = $this->apiHandler->init($storeCode, ScopeInterface::SCOPE_STORE);

        // Check if response is declined immediately
        $isDeclined = is_array($response) && ($response['status'] ?? null) === 'Declined';

        // Standard API response validation; the APM method returns null for an unsupported currency
        $isValidResponse = is_array($response) && $api->isValidResponse($response);

        if (!$isValidResponse || $isDeclined) {
            $this->setAttemptState(AttemptStore::STATE_FAILED, ['payment_id' => (string)($response['id'] ?? '')]);
            $failure = $this->getRefusalMessage($response, $isDeclined);

            return null;
        }

        // From here on the payment is taken: record it so that it can be reversed if the order fails
        $this->recordAcceptedPayment($quote, $response, $reference);

        // Only the owner of the attempt may create and save its order: renew the lease for that, or stop
        if (!$this->attemptStore->renewLease(
            (int)$this->attempt['attempt_id'],
            $this->ownerToken,
            [AttemptStore::STATE_ACCEPTED]
        )) {
            throw new AttemptLeaseLostException(__('The payment attempt was taken over by another request.'));
        }

        // Create an order if processing is payment first
        $order = $order ?? $this->orderHandler->setMethodId($data['methodId'])->handleOrder($quote);
        $this->setAttemptState(AttemptStore::STATE_ACCEPTED, [
            'order_id' => (int)$order->getEntityId(),
            'increment_id' => (string)$order->getIncrementId(),
        ]);

        // Add the payment info to the order
        $order = $this->utilities->setPaymentData($order, $response, $data);

        // Set order status to pending payment
        $order->setStatus('awaiting_payment');

        // Save the order
        $this->orderRepository->save($order);
        $this->recordPlacedOrder($order);

        // MB WAY is confirmed in the shopper's app: wait for it on the status page
        if (($data['source'] ?? null) === 'mbway') {
            $this->setUrlRedirect('checkout_com/onepage/status');
        }

        // Check for redirection, e.g. 3-D Secure
        if (isset($response['_links']['redirect']['href'])) {
            $this->setUrlRedirect((string)$response['_links']['redirect']['href']);
        }

        return $order;
    }

    /**
     * Record the reference, amount and order of the attempt before its payment is requested
     *
     * @param array $data
     * @return void
     * @throws AttemptLeaseLostException when this request no longer owns the attempt
     */
    private function bindAttempt(array $data): void
    {
        $attemptId = (int)$this->attempt['attempt_id'];

        if (!$this->attemptStore->transition(
            $attemptId,
            [AttemptStore::STATE_REQUESTED],
            AttemptStore::STATE_REQUESTED,
            $data,
            $this->ownerToken
        )) {
            throw new AttemptLeaseLostException(__('The payment attempt was taken over by another request.'));
        }

        $this->attempt = $this->attemptStore->get($attemptId) ?? $this->attempt;
    }

    /**
     * Handle a payment request that threw instead of answering
     *
     * A request the gateway refused (an HTTP 4xx answer) or that was never sent (an error before the SDK call)
     * took no payment. Anything else (no answer, timeout, 5xx, idempotency conflict) may have been processed:
     * the outcome is unknown, the attempt keeps the quote on hold and is reconciled by looking up the attempt's
     * payments before another payment is allowed.
     *
     * @param Throwable $exception
     * @return Phrase the message for the shopper
     */
    private function handleRequestFailure(Throwable $exception): Phrase
    {
        $this->logger->write('Checkout.com payment request failed: ' . $exception->getMessage());

        if (isset($exception->error_details)) {
            $this->logger->write('Checkout.com API error: ' . json_encode($exception->error_details));
        }

        $httpStatus = $exception instanceof CheckoutApiException && $exception->http_metadata !== null
            ? (int)$exception->http_metadata->getStatusCode()
            : 0;

        if (!$exception instanceof CheckoutApiException
            || ($httpStatus >= 400 && $httpStatus < 500 && !in_array($httpStatus, self::AMBIGUOUS_HTTP_STATUSES, true))
        ) {
            $this->setAttemptState(AttemptStore::STATE_FAILED);

            return __('The transaction could not be processed.');
        }

        $this->psrLogger->warning('Checkout.com: payment request outcome unknown, the cart is on hold', [
            'attempt_id' => $this->attempt['attempt_id'],
            'reference' => $this->attempt['reference'],
            'http_status' => $httpStatus,
            'error' => $exception->getMessage(),
        ]);

        // The reconciler cleans up this attempt's order itself if it finds the payment was not taken
        $this->keepOnHold = true;
        $this->attempt = $this->attemptReconciler->reconcile($this->attempt, true, $this->ownerToken);

        return $this->getHoldMessage($this->attempt) ?? __('The transaction could not be processed.');
    }

    /**
     * Record a payment the gateway accepted and log it
     *
     * @param Quote $quote
     * @param array $response
     * @param string $reference
     * @return void
     */
    private function recordAcceptedPayment(Quote $quote, array $response, string $reference): void
    {
        $paymentId = (string)($response['id'] ?? '');
        $this->acceptedStatus = (string)($response['status'] ?? '');

        $this->psrLogger->info('Checkout.com: payment accepted', [
            'payment_id' => $paymentId,
            'status' => $this->acceptedStatus,
            'reference' => $reference,
            'quote_id' => $quote->getId(),
        ]);

        $this->setAttemptState(AttemptStore::STATE_ACCEPTED, ['payment_id' => $paymentId]);
    }

    /**
     * Record the order saved with the accepted payment; never fails the placed order
     *
     * A pending payment (MB WAY, 3-D Secure) keeps the quote on hold until the gateway reports its outcome. If the
     * state cannot be written, the attempt stays accepted: once the lease expires the reconciler finds the saved
     * order carrying the payment and completes the attempt; it never reverses a payment of a saved order.
     *
     * @param Order $order
     * @return void
     */
    private function recordPlacedOrder(Order $order): void
    {
        $isPending = GatewayPayments::classify($this->acceptedStatus) === GatewayPayments::OUTCOME_PENDING;

        if (!$this->setAttemptState(
            $isPending ? AttemptStore::STATE_PLACED : AttemptStore::STATE_COMPLETED,
            ['order_id' => (int)$order->getEntityId(), 'increment_id' => (string)$order->getIncrementId()]
        )) {
            $this->psrLogger->critical('Checkout.com: order placed but its payment attempt could not be updated', [
                'attempt_id' => $this->attempt['attempt_id'],
                'order_increment' => $order->getIncrementId(),
            ]);
        }

        try {
            $this->paymentAttempt->remember((int)$this->attempt['attempt_id']);
        } catch (Throwable $e) {
            $this->psrLogger->error('Checkout.com: placed order could not be recorded in the session', [
                'order_increment' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Handle an order that failed after the gateway accepted its payment
     *
     * A payment the shopper still has to approve (pending) cannot be voided: the attempt stays on hold and is
     * reversed by the reconciler if it is approved after all. Otherwise a void (or refund) is claimed and requested
     * by this request, which owns the attempt; the order and cart are only cleaned up once the gateway confirms it.
     * If it cannot be requested or is declined, or another live order exists for the cart, the order is kept for a
     * manual review, the merchant is alerted with a critical log entry and the shopper is asked to contact the
     * store instead of paying again.
     *
     * @param Quote $quote
     * @param mixed $order the order this attempt created, if any
     * @param Throwable $exception
     * @return Phrase the message for the shopper
     */
    private function handleFailureAfterAcceptance(Quote $quote, $order, Throwable $exception): Phrase
    {
        $this->keepOnHold = true;

        if (empty($this->attempt['order_id'])) {
            // The error may have occurred after the order was placed but before it was returned
            $order = $this->orderHandler->isOrder($order) ? $order : $this->findAttemptOrder($quote);

            if ($order !== null) {
                $this->setAttemptState(AttemptStore::STATE_ACCEPTED, [
                    'order_id' => (int)$order->getEntityId(),
                    'increment_id' => (string)$order->getIncrementId(),
                ]);
            }
        }

        $this->psrLogger->error('Checkout.com: payment accepted but the order failed', [
            'attempt_id' => $this->attempt['attempt_id'],
            'payment_id' => $this->attempt['payment_id'],
            'reference' => $this->attempt['reference'],
            'quote_id' => $quote->getId(),
            'status' => $this->acceptedStatus,
            'error' => $exception->getMessage(),
        ]);

        if (GatewayPayments::classify($this->acceptedStatus) !== GatewayPayments::OUTCOME_PENDING) {
            $this->attempt = $this->attemptReconciler->reverse(
                $this->attempt,
                $this->acceptedStatus,
                true,
                $this->ownerToken
            );
        }

        return $this->getHoldMessage($this->attempt)
            ?? __('Your order could not be completed, so your payment was cancelled. Please try again.');
    }

    /**
     * Change the state of the current attempt as its owner, without failing the shopper's request
     *
     * @param string $state
     * @param array $data
     * @return bool whether the change was applied
     */
    private function setAttemptState(string $state, array $data = []): bool
    {
        if ($this->attempt === null) {
            return false;
        }

        try {
            $attemptId = (int)$this->attempt['attempt_id'];
            $changed = $this->attemptStore->transition(
                $attemptId,
                [$this->attempt['state']],
                $state,
                $data,
                $this->ownerToken
            );
            $this->attempt = $this->attemptStore->get($attemptId) ?? $this->attempt;

            return $changed;
        } catch (Throwable $e) {
            $this->psrLogger->error('Checkout.com: payment attempt state could not be saved', [
                'attempt_id' => $this->attempt['attempt_id'],
                'state' => $state,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Get the message for a shopper whose cart is held by an attempt, or null when the attempt holds nothing
     *
     * @param array $attempt
     * @return Phrase|null
     */
    private function getHoldMessage(array $attempt): ?Phrase
    {
        return match ($attempt['state']) {
            AttemptStore::STATE_REQUESTED, AttemptStore::STATE_ACCEPTED => __(
                'We could not confirm whether your payment went through. Please do not pay again yet: we are'
                . ' checking it with the payment provider, and a payment taken without an order is given back'
                . ' automatically. Please try again in a few minutes.'
            ),
            AttemptStore::STATE_PLACED => __(
                'A payment for this cart is still waiting for confirmation. Please do not pay again; you will'
                . ' receive an email once it is confirmed.'
            ),
            AttemptStore::STATE_REVERSING, AttemptStore::STATE_REVERSAL_PENDING => __(
                'Your order could not be completed, so we are cancelling your payment. Please do not pay again'
                . ' until the cancellation is confirmed; this usually takes a few minutes.'
            ),
            AttemptStore::STATE_UNRECONCILED,
            AttemptStore::STATE_CLEANING,
            AttemptStore::STATE_CLEANUP_FAILED,
            AttemptStore::STATE_NEEDS_RECONCILIATION => $this->getUnreconciledMessage((string)$attempt['reference']),
            AttemptStore::STATE_COMPLETED => __(
                'This cart has already been ordered. Please check your orders before paying again.'
            ),
            AttemptStore::STATE_REVERSED => __(
                'Your order could not be completed, so your payment was cancelled. Please try again.'
            ),
            default => null,
        };
    }

    /**
     * Get the message for a shopper whose payment may have been taken without an order
     *
     * @param string $reference
     * @return Phrase
     */
    private function getUnreconciledMessage(string $reference): Phrase
    {
        return __(
            'We could not complete your order, but your payment may have been taken. Please do not pay again;'
            . ' contact us and quote reference %1.',
            $reference
        );
    }

    /**
     * Get the message for the shopper when the gateway refused the payment
     *
     * @param array|null $response
     * @param bool $isDeclined
     * @return Phrase|string
     */
    private function getRefusalMessage(?array $response, bool $isDeclined): Phrase|string
    {
        if ($isDeclined) {
            return isset($response['response_summary'])
                ? __('Your payment was declined. Reason: %1', $response['response_summary'])
                : __('Your payment was declined.');
        }

        if (isset($response['response_code'])) {
            return $this->paymentErrorHandler->getErrorMessage((string)$response['response_code']);
        }

        $debug = $this->scopeConfig->getValue('settings/checkoutcom_configuration/debug', ScopeInterface::SCOPE_STORE);
        $gatewayResponses = $this->scopeConfig->getValue(
            'settings/checkoutcom_configuration/gateway_responses',
            ScopeInterface::SCOPE_STORE
        );

        if ($debug && $gatewayResponses) {
            $this->logger->write($this->json->serialize($response));
        }

        return __('The transaction could not be processed.');
    }

    /**
     * Get the payment request data of a payment method from the session
     *
     * @param string $method
     * @return array|null null when this service cannot pay with the method
     */
    private function getPaymentData(string $method): ?array
    {
        $data = match ($method) {
            'checkoutcom_card_payment' => [
                'cardToken' => $this->session->getData(CheckoutComCard::PAYMENT_TOKEN),
                'cardBin' => $this->session->getData(CheckoutComCard::PAYMENT_CARD_BIN),
                'preferredScheme' => $this->session->getData(CheckoutComCard::PAYMENT_PREFERRED_SCHEME),
                'saveCard' => $this->session->getData(CheckoutComCard::SAVE_CARD),
            ],
            'checkoutcom_vault' => [
                'publicHash' => $this->session->getData(CheckoutComVault::PUBLIC_HASH)
            ],
            'checkoutcom_google_pay' => [
                'cardToken' => $this->session->getData(CheckoutComGooglePay::PAYMENT_TOKEN),
                'source' => $this->session->getData(CheckoutComGooglePay::PAYMENT_SOURCE)
            ],
            'checkoutcom_apple_pay' => [
                'cardToken' => $this->session->getData(CheckoutComApplePay::PAYMENT_TOKEN),
                'source' => $this->session->getData(CheckoutComApplePay::PAYMENT_SOURCE)
            ],
            'checkoutcom_apm' => $this->getApmData(),
            default => null
        };

        if ($data !== null) {
            $data['methodId'] = $method;
        }

        return $data;
    }

    /**
     * Refuse the placement with a message for the shopper
     *
     * @param Phrase|string|null $message
     * @return never
     * @throws LocalizedException
     */
    private function refuse(Phrase|string|null $message): never
    {
        $phrase = $message instanceof Phrase
            ? $message
            : __((string)$message ?: 'An error has occurred, please select another payment method');

        $this->errorMessage = (string)$phrase;

        throw new LocalizedException($phrase);
    }

    /**
     * Clean up after a failed payment that took no money: the attempt's order first, then its cart
     *
     * Acts only on the quote being paid for and on the order this attempt created. When no order was created,
     * the quote is still the shopper's active cart and is left as it is; the session's last order (which may be
     * an earlier, successful purchase) is never touched. When the order cannot be cancelled or deleted, the
     * cart is not given back: both stay as they are for a manual review.
     *
     * @param Quote $quote
     * @param mixed $order the order this attempt created, if any
     * @param string $failure the payment failure, for the log
     * @return void
     */
    private function cleanupFailedAttempt(Quote $quote, $order, string $failure): void
    {
        try {
            if (!$this->orderHandler->isOrder($order)) {
                // The error may have occurred after the order was placed but before it was returned
                $order = $this->findAttemptOrder($quote);
            }

            if ($order === null) {
                return;
            }

            $this->failedAttemptCleaner->cleanup((int)$order->getQuoteId(), $order);
        } catch (Throwable $cleanupException) {
            // The shopper still gets the payment failure; the order and the inactive cart are left for review
            $this->psrLogger->critical('Checkout.com: failed payment could not be cleaned up', [
                'quote_id' => $quote->getId(),
                'order_increment' => $this->orderHandler->isOrder($order) ? $order->getIncrementId() : null,
                'payment_error' => $failure,
                'cleanup_error' => $cleanupException->getMessage(),
            ]);
        }
    }

    /**
     * Find the order placed from the quote under the order number reserved for this attempt
     *
     * @param Quote $quote
     * @return Order|null
     */
    private function findAttemptOrder(Quote $quote): ?Order
    {
        $reservedOrderId = (string)$quote->getReservedOrderId();

        if ($reservedOrderId === '' || !$quote->getId()) {
            return null;
        }

        $order = $this->orderHandler->getOrder([
            'increment_id' => $reservedOrderId,
            'quote_id' => (int)$quote->getId(),
            'store_id' => (int)$quote->getStoreId(),
        ]);

        return $this->orderHandler->isOrder($order) ? $order : null;
    }

    /**
     * Check if the token is empty and the payment method is card or a wallet
     *
     * @param array $paymentData
     *
     * @return bool
     */
    public function isEmptyCardToken(array $paymentData): bool
    {
        if (in_array(
            $paymentData['methodId'],
            ['checkoutcom_card_payment', 'checkoutcom_google_pay', 'checkoutcom_apple_pay'],
            true
        )) {
            if (empty($paymentData['cardToken'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Request payment to API handler
     *
     * @param CartInterface $quote
     * @param array $data
     * @param float $amount
     * @param string $currencyCode
     * @param string $reference
     *
     * @return array|null
     * @throws LocalizedException
     */
    protected function requestPayment(
        CartInterface $quote,
        array $data,
        float $amount,
        string $currencyCode,
        string $reference
    ): ?array {
        if ($quote->getPayment()->getMethod() === null) {
            $paymentMethod = $data['methodId'];
            $quote->setPaymentMethod($paymentMethod);
            $quote->getPayment()->importData(['method' => $paymentMethod]);
        }

        $attemptKey = (string)($this->attempt['idempotency_key'] ?? '');

        // MB WAY is not supported by the gateway's legacy APM handler: build and send it here, with the attempt
        // key as metadata and idempotency key
        if (($data['source'] ?? null) === 'mbway') {
            return $this->mbWayPaymentRequest->send($quote, $data, $amount, $currencyCode, $reference, $attemptKey);
        }

        // Get the method id
        $methodId = $quote->getPayment()->getMethodInstance()->getCode();

        // Send the charge request. The gateway's method classes take no idempotency key; the attempt key is added
        // to their metadata (AttemptMetadataPlugin), so a lost response is matched to this attempt by it
        return $this->attemptContext->run(
            $attemptKey,
            fn () => $this->methodHandler->get($methodId)->sendPaymentRequest($data, $amount, $currencyCode, $reference)
        );
    }

    /**
     * Set redirect URL for payment method
     *
     * @param string $url
     * @return void
     */
    public function setUrlRedirect(string $url): void
    {
        $this->urlRedirect = $url;
    }

    /**
     * Get redirect URL for payment method
     *
     * @param Quote $quote
     * @param int|null $orderId
     * @return string
     */
    public function getRedirectUrl(Quote $quote, ?int $orderId = null): string
    {
        return $this->urlRedirect;
    }

    /**
     * Get error message
     *
     * @return string|null
     */
    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    /**
     * Get alternative payment method data
     *
     * Only the fields allowed for the selected method are taken from the session, so they can never replace
     * source, methodId or anything else in the payment request. Their values are not checked here: the
     * place-order service validates them with ApmDataValidator and refuses the payment when they are invalid.
     *
     * @return array|null null when no known alternative payment method is selected
     */
    public function getApmData(): ?array
    {
        $selectedApm = $this->session->getData(CheckoutComApm::SELECTED_APM);

        if (!is_string($selectedApm) || !isset(CheckoutComApm::APM_FIELDS[$selectedApm])) {
            return null;
        }

        $apmData = $this->session->getData(CheckoutComApm::APM_DATA) ?: [];
        $methodData = is_array($apmData[$selectedApm] ?? null) ? $apmData[$selectedApm] : [];

        $data = [
            'methodId' => 'checkoutcom_apm',
            'source' => $selectedApm
        ];

        foreach (array_keys(CheckoutComApm::APM_FIELDS[$selectedApm]) as $field) {
            $value = $methodData[$field] ?? null;

            if (is_string($value)) {
                $data[$field] = $value;
            }
        }

        return $data;
    }
}
