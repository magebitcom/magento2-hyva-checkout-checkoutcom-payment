<?php
/**
 * @copyright Copyright (c) 2024 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Magewire\Payment;

use Checkout\HttpMetadata;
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
use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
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
     * When the order fails after this is set, the attempt is not cleaned up: the payment has been taken.
     *
     * @var array|null
     */
    private ?array $acceptedPayment = null;

    /**
     * Entity id of the order this place-order attempt created, as returned by the gateway's handleOrder()
     *
     * The failed-payment cleanup only ever acts on this order; it never looks an order up.
     *
     * @var int|null
     */
    private ?int $createdOrderId = null;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param QuoteHandlerService $quoteHandler
     * @param OrderHandlerService $orderHandler
     * @param OrderStatusHandlerService $orderStatusHandler
     * @param MethodHandlerService $methodHandler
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
     * @param AbstractOrderData|null $orderData
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly QuoteHandlerService $quoteHandler,
        private readonly OrderHandlerService $orderHandler,
        private readonly OrderStatusHandlerService $orderStatusHandler,
        private readonly MethodHandlerService $methodHandler,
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
        $this->createdOrderId = null;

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
            $order = $orderFirst ? $this->createOrder($quote, $data) : null;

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
            if ($this->acceptedPayment !== null) {
                // The payment was taken but its order failed: no cleanup, keep both for the merchant to reconcile
                $this->keepAcceptedPayment($quote, $order, $e);
            }

            $failure = __('The transaction could not be processed. It is highly likely that the used card has issues, or that the given shipping or billing details contain problematic data.');
            $this->logDiagnostics(function () use ($e) {
                if (isset($e->error_details)) {
                    $this->logger->write("Checkout.com API error: " . json_encode($e->error_details ?? []));
                }
                $this->logger->write($e->getMessage());
            });
        }

        $this->logDiagnostics(fn () => $this->logger->write((string)$failure));

        try {
            $this->cleanupFailedAttempt($order);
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

        // Classify the response before anything that can fail: once the gateway accepted the payment, a later
        // error must be handled as an accepted payment, never as a refusal

        // Check if response is declined immediately
        $isDeclined = is_array($response) && ($response['status'] ?? null) === 'Declined';

        // Standard API response validation; the APM method returns null for an unsupported currency
        $isValidResponse = is_array($response) && $this->isValidResponse($response);

        if ($isValidResponse && !$isDeclined) {
            // From here on the payment is taken: record it so that a later failure keeps it for reconciliation
            $this->recordAcceptedPayment($quote, $response, $reference);
        }

        // Logging
        $this->logDiagnostics(fn () => $this->logger->display($response));

        if (!$isValidResponse || $isDeclined) {
            $failure = $this->getRefusalMessage($response, $isDeclined);

            return null;
        }

        // Create an order if processing is payment first
        $order = $order ?? $this->createOrder($quote, $data);

        // Add the payment info to the order
        $order = $this->utilities->setPaymentData($order, $response, $data);

        // Set order status to pending payment
        $order->setStatus('awaiting_payment');

        // Save the order
        $this->orderRepository->save($order);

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
     * Create the order from the quote and remember it as the order of this attempt
     *
     * @param Quote $quote
     * @param array $data
     * @return Order
     * @throws LocalizedException|Throwable
     */
    private function createOrder(Quote $quote, array $data): Order
    {
        $order = $this->orderHandler->setMethodId($data['methodId'])->handleOrder($quote);

        if ($this->orderHandler->isOrder($order)) {
            $this->createdOrderId = (int)$order->getEntityId();
        }

        return $order;
    }

    /**
     * Record a payment the gateway accepted in this attempt, and log it
     *
     * @param Quote $quote
     * @param array $response
     * @param string $reference
     * @return void
     */
    private function recordAcceptedPayment(Quote $quote, array $response, string $reference): void
    {
        $this->acceptedPayment = [
            'id' => (string)($response['id'] ?? ''),
            'status' => (string)($response['status'] ?? ''),
            'reference' => $reference,
        ];

        $this->logDiagnostics(fn () => $this->psrLogger->info('Checkout.com: payment accepted', [
            'payment_id' => $this->acceptedPayment['id'],
            'status' => $this->acceptedPayment['status'],
            'reference' => $reference,
            'quote_id' => $quote->getId(),
        ]));
    }

    /**
     * Whether the gateway answered the payment request with a successful HTTP status
     *
     * Same check as the gateway's ApiHandlerService::isValidResponse(), without its API initialisation and
     * diagnostic logging, so that classifying the response cannot fail.
     *
     * @param array $response
     * @return bool
     */
    private function isValidResponse(array $response): bool
    {
        $metadata = $response['http_metadata'] ?? null;

        return $metadata instanceof HttpMetadata
            && in_array((int)$metadata->getStatusCode(), ApiHandlerService::VALID_RESPONSE_CODE, true);
    }

    /**
     * Write diagnostic log entries without ever letting a logging failure reach the payment handling
     *
     * @param callable $log
     * @return void
     */
    private function logDiagnostics(callable $log): void
    {
        try {
            $log();
        } catch (Throwable) {
            // Diagnostics only: the payment outcome is already decided and must not change because of the log
            return;
        }
    }

    /**
     * Keep a payment the gateway accepted after its order could not be completed
     *
     * The payment is not voided or refunded here and the attempt is not cleaned up: the order (if any) is kept
     * and the cart is not given back, so the merchant can reconcile the payment with the order. The merchant is
     * alerted with a critical log entry, and the shopper is asked to contact the store instead of paying again.
     *
     * The quote is deactivated and detached from the session: when Magento rejected the order before
     * submitting the quote, it would otherwise stay a payable cart and a second submission could charge again.
     *
     * @param Quote $quote
     * @param mixed $order the order this attempt created, if any
     * @param Throwable $exception
     * @return never
     * @throws LocalizedException always, with the message for the shopper
     */
    private function keepAcceptedPayment(Quote $quote, $order, Throwable $exception): never
    {
        $payment = $this->acceptedPayment;

        $this->logDiagnostics(fn () => $this->psrLogger->critical(
            'Checkout.com: payment accepted but the order failed. Reconcile the payment with the order manually.',
            [
                'payment_id' => $payment['id'],
                'status' => $payment['status'],
                'reference' => $payment['reference'],
                'quote_id' => $quote->getId(),
                'order_increment' => $this->orderHandler->isOrder($order) ? $order->getIncrementId() : null,
                'error' => $exception->getMessage(),
            ]
        ));

        try {
            $this->quoteRestorer->release($quote);
        } catch (Throwable $releaseException) {
            $this->logDiagnostics(fn () => $this->psrLogger->critical(
                'Checkout.com: the cart of an accepted payment could not be deactivated',
                ['quote_id' => $quote->getId(), 'error' => $releaseException->getMessage()]
            ));
        }

        $this->refuse($this->getUnreconciledMessage($payment['reference']));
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
            $this->logDiagnostics(fn () => $this->logger->write($this->json->serialize($response)));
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
     * Acts only on the order this attempt created, identified by the entity id handleOrder() returned in this
     * call, and on that order's quote. No order is ever looked up: an order found by quote, store and reserved
     * order number may belong to another, successful request for the same cart. When this attempt created no
     * order (always the case for a refused payment in payment-first mode), nothing is cleaned up and the quote
     * stays the shopper's cart. Runs at most once per attempt, even when it fails.
     *
     * @param mixed $order the order this attempt created, if any
     * @return void
     * @throws LocalizedException
     */
    private function cleanupFailedAttempt($order): void
    {
        if ($this->isAttemptCleanedUp) {
            return;
        }

        $this->isAttemptCleanedUp = true;

        if ($this->createdOrderId === null
            || !$this->orderHandler->isOrder($order)
            || (int)$order->getEntityId() !== $this->createdOrderId
        ) {
            return;
        }

        $this->quoteRestorer->restore((int)$order->getQuoteId(), $order);

        if ($this->config->isPaymentWithOrderFirst()) {
            $this->orderStatusHandler->handleFailedPayment($order);
        } else {
            // Payment first: cancel and delete the order as checkoutcom/magento2 does for a failed payment-first
            // order; an order whose payment was accepted never gets here (see keepAcceptedPayment())
            $this->orderHandler->deleteOrder($order);
        }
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
