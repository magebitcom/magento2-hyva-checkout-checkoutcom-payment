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
use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface as MessageManagerInterface;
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
     * @param MessageManagerInterface $messageManager
     * @param CartManagementInterface $cartManagement
     * @param AttemptQuoteRestorer $quoteRestorer
     * @param ApmDataValidator $apmDataValidator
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
        private readonly MessageManagerInterface $messageManager,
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
     * The logic is based on \Magebit\CheckoutCom\Controller\Payment\PlaceOrder::execute
     *
     * @param Quote $quote
     * @return int
     * @throws LocalizedException when a failed payment could not be cleaned up
     */
    public function placeOrder(Quote $quote): int
    {
        $url = '';
        $message = '';
        $debugMessage = '';
        $success = false;
        $log = true;
        $order = null;
        $this->isAttemptCleanedUp = false;

        try {
            $method = $quote->getPayment()->getMethod();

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
                    'methodId' => 'checkoutcom_google_pay',
                    'cardToken' => $this->session->getData(CheckoutComGooglePay::PAYMENT_TOKEN),
                    'source' => $this->session->getData(CheckoutComGooglePay::PAYMENT_SOURCE)
                ],
                'checkoutcom_apple_pay' => [
                    'methodId' => 'checkoutcom_apple_pay',
                    'cardToken' => $this->session->getData(CheckoutComApplePay::PAYMENT_TOKEN),
                    'source' => $this->session->getData(CheckoutComApplePay::PAYMENT_SOURCE)
                ],
                'checkoutcom_apm' => $this->getApmData(),
                default => null
            };

            if ($data !== null) {
                $data['methodId'] = $method;
            }

            // The exact APM data sent to Checkout.com must be complete and valid before any order is reserved
            $apmError = $data !== null && $method === 'checkoutcom_apm'
                ? $this->apmDataValidator->validate((string)$data['source'], $data)
                : null;

            if ($apmError !== null) {
                $message = $apmError;
            } elseif ($data !== null && !$this->isEmptyCardToken($data)) {
                // Reserved an order
                /** @var string $reservedOrderId */
                $reservedOrderId = $this->config->isPaymentWithPaymentFirst() ? $this->quoteHandler->getReference($quote) : null;

                //Create order if it is needed before payment
                $order = $this->config->isPaymentWithOrderFirst() ? $this->orderHandler->setMethodId($data['methodId'])->handleOrder($quote) : null;

                // Process the payment
                if (($this->config->isPaymentWithPaymentFirst() && $this->quoteHandler->isQuote($quote) && $reservedOrderId !== null)
                    || ($this->config->isPaymentWithOrderFirst() && $this->orderHandler->isOrder($order))
                ) {
                    $log = false;
                    // Get the debug config value
                    $debug = $this->scopeConfig->getValue(
                        'settings/checkoutcom_configuration/debug',
                        ScopeInterface::SCOPE_STORE
                    );

                    // Get the gateway response config value
                    $gatewayResponses = $this->scopeConfig->getValue(
                        'settings/checkoutcom_configuration/gateway_responses',
                        ScopeInterface::SCOPE_STORE
                    );

                    //Init values to request payment
                    $amount = (float)$this->config->isPaymentWithPaymentFirst() ? $quote->getGrandTotal() : $order->getGrandTotal();
                    $currency = (string)$this->config->isPaymentWithPaymentFirst() ? $quote->getQuoteCurrencyCode() : $order->getOrderCurrencyCode();
                    $reference = (string)$this->config->isPaymentWithPaymentFirst() ? $reservedOrderId : $order->getIncrementId();

                    // Get response and success
                    $response = $this->requestPayment($quote, $data, $amount, $currency, $reference);

                    // Logging
                    $this->logger->display($response);

                    // Get the store code
                    $storeCode = $this->storeManager->getStore()->getCode();

                    // Process the response
                    $api = $this->apiHandler->init($storeCode, ScopeInterface::SCOPE_STORE);

                    // Check if response is declined immediately
                    $isDeclined = isset($response['status']) && $response['status'] === 'Declined';

                    // Check if it's MB WAY payment
                    $isMbWay = isset($data['source']) && $data['source'] === 'mbway';

                    // Standard API response validation
                    $isValidResponse = $api->isValidResponse($response);

                    if ($isValidResponse && !$isDeclined) {
                        // Create an order if processing is payment first
                        $order = $order === null ? $this->orderHandler->setMethodId($data['methodId'])->handleOrder($quote) : $order;

                        // Add the payment info to the order
                        $order = $this->utilities->setPaymentData($order, $response, $data);

                        // Set order status to pending payment
                        $order->setStatus('awaiting_payment');

                        // Check for redirection
                        if (isset($response['_links']['redirect']['href'])) {
                            $url = $response['_links']['redirect']['href'];
                        }

                        // Special handling for MB WAY
                        if ($isMbWay) {
                            // Redirect to waiting page - order increment will be retrieved from getLastRealOrder()
                            $this->setUrlRedirect('checkout_com/onepage/status');
                        }

                        // Save the order
                        $this->orderRepository->save($order);
                        // Update the response parameters
                        $success = true;
                    } else {
                        // Payment failed or declined
                        if ($isDeclined) {
                            // Handle declined payment specifically
                            if (isset($response['response_summary'])) {
                                $message = __('Your payment was declined. Reason: %1', $response['response_summary']);
                            } else {
                                $message = __('Your payment was declined.');
                            }
                        } elseif (isset($response['response_code'])) {
                            $message = $this->paymentErrorHandler->getErrorMessage($response['response_code']);
                        } else {
                            $message = __('The transaction could not be processed.');
                            if ($debug && $gatewayResponses) {
                                $debugMessage = $this->json->serialize($response);
                            }
                        }

                        // Give the cart back and handle the order this attempt created
                        $this->cleanupFailedAttempt($quote, $order);
                    }
                } else {
                    // Payment failed
                    $message = __('The order could not be processed.');
                }
            } elseif ($data === null) {
                // Not a Checkout.com method this service can pay with, or no valid alternative payment selected
                $message = __('The selected payment method is not available.');
            } else {
                // No token found
                $message = __('Please enter valid card details.');
            }
        } catch (Throwable $e) {
            $message = __('The transaction could not be processed. It is highly likely that the used card has issues, or that the given shipping or billing details contain problematic data.');
            if (isset($e->error_details)) {
                $this->logger->write("Checkout.com API error: " . json_encode($e->error_details ?? []));
            }
            $success = false;
            $this->logger->write($e->getMessage());

            try {
                $this->cleanupFailedAttempt($quote, $order);
            } catch (Throwable $cleanupException) {
                // The shopper still gets the payment failure below; the cleanup is not retried
                $this->psrLogger->critical('Checkout.com: failed payment could not be cleaned up', [
                    'quote_id' => $quote->getId(),
                    'order_increment' => $this->orderHandler->isOrder($order) ? $order->getIncrementId() : null,
                    'payment_error' => $e->getMessage(),
                    'cleanup_error' => $cleanupException->getMessage(),
                ]);
            }
        } finally {
            if ($log) {
                $this->logger->write($message);
            }

            if ($success) {
                if ($url) {
                    $this->setUrlRedirect($url);
                }
            } else {
                $this->errorMessage = $message ? (string)$message: 'An error has occurred, please select another payment method';
                $this->messageManager->addErrorMessage(__($this->errorMessage));

                if ($debugMessage) {
                    $this->logger->write($debugMessage);
                }

                $this->setUrlRedirect('hyva_checkout/index');
            }
        }

        return 1;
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
