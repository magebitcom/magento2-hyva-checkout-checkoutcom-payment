<?php
/**
 * @copyright Copyright (c) 2024 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Magewire\Payment;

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
use Magebit\CheckoutComPayment\Model\Payment\PaymentReversal;
use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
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
     * Whether the failed-payment cleanup already ran for the current place-order attempt
     *
     * @var bool
     */
    private bool $isAttemptCleanedUp = false;

    /**
     * Payment the gateway accepted in the current place-order attempt: id, status and reference
     *
     * @var array|null
     */
    private ?array $acceptedPayment = null;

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
     * @param AttemptQuoteRestorer $quoteRestorer
     * @param ApmDataValidator $apmDataValidator
     * @param PaymentAttempt $paymentAttempt
     * @param PaymentReversal $paymentReversal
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
        private readonly AttemptQuoteRestorer $quoteRestorer,
        private readonly ApmDataValidator $apmDataValidator,
        private readonly PaymentAttempt $paymentAttempt,
        private readonly PaymentReversal $paymentReversal,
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
     * @param Quote $quote
     * @return int the order entity id
     * @throws LocalizedException when the order could not be placed or the payment failed
     */
    public function placeOrder(Quote $quote): int
    {
        $this->urlRedirect = parent::REDIRECT_PATH;
        $this->errorMessage = null;
        $this->isAttemptCleanedUp = false;
        $this->acceptedPayment = null;

        // A payment taken for this cart could not be given back after its order failed: never take another
        if ($this->paymentAttempt->hasUnreconciledPayment((int)$quote->getId())) {
            $this->refuse($this->getUnreconciledMessage((string)$this->paymentAttempt->get()['reference']));
        }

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
        } catch (Throwable $e) {
            $failure = __('The transaction could not be processed. It is highly likely that the used card has issues, or that the given shipping or billing details contain problematic data.');
            if (isset($e->error_details)) {
                $this->logger->write("Checkout.com API error: " . json_encode($e->error_details ?? []));
            }
            $this->logger->write($e->getMessage());

            if ($this->acceptedPayment !== null) {
                // Never leave a payment taken without an order: give it back, or stop and ask for help
                $this->reverseAcceptedPayment($quote, $order, $e);
                $failure = __('Your order could not be completed, so your payment was cancelled. Please try again.');
            }
        }

        $this->logger->write((string)$failure);

        try {
            $this->cleanupFailedAttempt($quote, $order);
        } catch (Throwable $cleanupException) {
            // The shopper still gets the payment failure below; the cleanup is not retried
            $this->psrLogger->critical('Checkout.com: failed payment could not be cleaned up', [
                'quote_id' => $quote->getId(),
                'order_increment' => $this->orderHandler->isOrder($order) ? $order->getIncrementId() : null,
                'payment_error' => (string)$failure,
                'cleanup_error' => $cleanupException->getMessage(),
            ]);
        }

        $this->refuse($failure);
    }

    /**
     * Request the payment and, when the gateway accepts it, complete and save the order
     *
     * @param Quote $quote
     * @param mixed $order the order created before the payment (order-first mode); set to the order created
     *                     after the payment was accepted (payment-first mode), so that a later failure sees it
     * @param array $data
     * @param string $reservedOrderId the reserved order number (payment-first mode)
     * @param Phrase|string|null $failure set to the message for the shopper when the gateway refuses the payment
     * @return Order|null the saved order, or null when the payment was refused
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

        // Get response and success
        $response = $this->requestPayment($quote, $data, $amount, $currency, $reference);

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
            $failure = $this->getRefusalMessage($response, $isDeclined);

            return null;
        }

        // From here on the payment is taken: record it so that it can be reversed if the order fails
        $this->recordAcceptedPayment($quote, $response, $reference, $data);

        // Create an order if processing is payment first
        $order = $order ?? $this->orderHandler->setMethodId($data['methodId'])->handleOrder($quote);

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
     * Record a payment the gateway accepted, in this attempt and in the checkout session, and log it
     *
     * @param Quote $quote
     * @param array $response
     * @param string $reference
     * @param array $data
     * @return void
     */
    private function recordAcceptedPayment(Quote $quote, array $response, string $reference, array $data): void
    {
        $this->acceptedPayment = [
            'id' => (string)($response['id'] ?? ''),
            'status' => (string)($response['status'] ?? ''),
            'reference' => $reference,
        ];

        $this->psrLogger->info('Checkout.com: payment accepted', [
            'payment_id' => $this->acceptedPayment['id'],
            'status' => $this->acceptedPayment['status'],
            'reference' => $reference,
            'quote_id' => $quote->getId(),
        ]);

        try {
            $this->paymentAttempt->recordAccepted(
                $quote,
                $reference,
                $this->acceptedPayment['id'],
                (string)$data['methodId'],
                isset($data['source']) ? (string)$data['source'] : null
            );
        } catch (Throwable $e) {
            $this->psrLogger->error('Checkout.com: accepted payment could not be recorded in the session', [
                'payment_id' => $this->acceptedPayment['id'],
                'quote_id' => $quote->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Record the order saved with the accepted payment; never fails the placed order
     *
     * @param Order $order
     * @return void
     */
    private function recordPlacedOrder(Order $order): void
    {
        try {
            $this->paymentAttempt->recordPlaced($order);
        } catch (Throwable $e) {
            $this->psrLogger->error('Checkout.com: placed order could not be recorded in the session', [
                'order_increment' => $order->getIncrementId(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Void or refund the payment accepted in this attempt after the order could not be completed
     *
     * When the gateway accepts the reversal, the attempt is cleaned up like any failed payment. When it does
     * not, the order (if any) is kept for a manual review, the cart is not given back, the merchant is alerted
     * with a critical log entry, and the shopper is asked to contact the store instead of paying again.
     *
     * @param Quote $quote
     * @param mixed $order the order this attempt created, if any
     * @param Throwable $exception
     * @return void
     * @throws LocalizedException when the payment could not be reversed
     */
    private function reverseAcceptedPayment(Quote $quote, $order, Throwable $exception): void
    {
        $payment = $this->acceptedPayment;
        $context = [
            'payment_id' => $payment['id'],
            'reference' => $payment['reference'],
            'quote_id' => $quote->getId(),
            'order_increment' => $this->orderHandler->isOrder($order) ? $order->getIncrementId() : null,
            'error' => $exception->getMessage(),
        ];

        $this->psrLogger->error('Checkout.com: payment accepted but the order failed, reversing the payment', $context);

        if ($this->paymentReversal->reverse($payment['id'], $payment['status'], $payment['reference'])) {
            $this->setAttemptState(PaymentAttempt::STATE_REVERSED);
            $this->psrLogger->warning('Checkout.com: payment of the failed order was reversed', $context);

            return;
        }

        // Keep everything as it is for the merchant to reconcile: no order cleanup, no cart restore
        $this->isAttemptCleanedUp = true;
        $this->setAttemptState(PaymentAttempt::STATE_UNRECONCILED);
        $this->psrLogger->critical(
            'Checkout.com: payment accepted but the order failed and the payment could not be voided or refunded.'
            . ' Reconcile it manually.',
            $context
        );

        $this->refuse($this->getUnreconciledMessage($payment['reference']));
    }

    /**
     * Change the state of the session's payment attempt record, without failing the shopper's request
     *
     * @param string $state
     * @return void
     */
    private function setAttemptState(string $state): void
    {
        try {
            $this->paymentAttempt->setState($state);
        } catch (Throwable $e) {
            $this->psrLogger->error('Checkout.com: payment attempt state could not be saved', [
                'state' => $state,
                'error' => $e->getMessage(),
            ]);
        }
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
     * Clean up after a failed payment attempt: give the shopper their cart back and handle the attempt's order
     *
     * Acts only on the quote being paid for and on the order this attempt created. When no order was created,
     * the quote is still the shopper's active cart and is left as it is; the session's last order (which may be
     * an earlier, successful purchase) is never touched. Runs at most once per attempt, even when it fails.
     *
     * @param Quote $quote
     * @param mixed $order the order this attempt created, if any
     * @return void
     * @throws LocalizedException
     */
    private function cleanupFailedAttempt(Quote $quote, $order): void
    {
        if ($this->isAttemptCleanedUp) {
            return;
        }

        $this->isAttemptCleanedUp = true;

        if (!$this->orderHandler->isOrder($order)) {
            // The error may have occurred after the order was placed but before it was returned
            $order = $this->findAttemptOrder($quote);
        }

        if ($order === null) {
            return;
        }

        $this->quoteRestorer->restore((int)$order->getQuoteId(), $order);

        if ($this->config->isPaymentWithOrderFirst()) {
            $this->orderStatusHandler->handleFailedPayment($order);
        } else {
            // Payment first: the order only exists because its payment was accepted, and that payment has
            // been reversed; cancel and delete it as checkoutcom/magento2 does for a failed payment-first order
            $this->orderHandler->deleteOrder($order);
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

        // Get the method id
        $methodId = $quote->getPayment()->getMethodInstance()->getCode();

        // Send the charge request
        return $this->methodHandler->get($methodId)->sendPaymentRequest($data, $amount, $currencyCode, $reference);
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
