<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Apm;

use Checkout\CheckoutApiException;
use Checkout\Common\Phone;
use Checkout\Payments\Request\PaymentRequest;
use Checkout\Payments\Request\Source\Apm\RequestMbwaySource;
use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger as CheckoutComLogger;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Methods\AlternativePaymentMethod;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;
use Magebit\CheckoutComPayment\Model\Payment\GatewayAmount;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Builds and sends the MB WAY payment request
 *
 * checkoutcom/magento2 (7.6.0 to 7.6.3) only offers MB WAY through Flow: its legacy APM handler
 * (AlternativePaymentMethod::sendPaymentRequest()) has no `mbway` in etc/apm.xml and no `mbway()` source
 * builder, so it returns null before sending anything. This class builds the request the way that handler's
 * createPayment() builds every other APM request (same metadata, amount conversion, reference, success/failure
 * URLs, customer, shipping, items, description, payment type, processing channel), with the MB WAY source and
 * the shopper's phone number under customer.phone as the Checkout.com API expects, and sends it with the
 * gateway's API client. The gateway's webhook handler finds the order by `reference` (the order number), so
 * webhooks for these payments are processed like any other APM payment.
 *
 * The amount is sent as integer minor units (GatewayAmount). The attempt key goes into the metadata
 * (`magebit_attempt`) and is the request's idempotency key; when the request's outcome is unknown (no answer, a
 * timeout, HTTP 5xx, 408 or 409) the same logical charge is sent once more with the same key, so Checkout.com
 * answers with the original payment instead of creating a second one.
 */
class MbWayPaymentRequest
{
    /**
     * The only currency MB WAY accepts
     */
    public const CURRENCY = 'EUR';

    /**
     * Payment metadata key carrying the attempt key, to match a payment found by reference or in a webhook
     */
    public const ATTEMPT_METADATA_KEY = GatewayPayments::ATTEMPT_METADATA_KEY;

    /**
     * HTTP statuses after which the request may have been processed and is resent with the same key
     */
    private const RESEND_HTTP_STATUSES = [0, 408, 409, 500, 502, 503, 504];

    /**
     * @param ApiHandlerService $apiHandler
     * @param GatewayAmount $gatewayAmount
     * @param Config $config
     * @param Utilities $utilities
     * @param StoreManagerInterface $storeManager
     * @param CheckoutComLogger $ckoLogger
     */
    public function __construct(
        private readonly ApiHandlerService $apiHandler,
        private readonly GatewayAmount $gatewayAmount,
        private readonly Config $config,
        private readonly Utilities $utilities,
        private readonly StoreManagerInterface $storeManager,
        private readonly CheckoutComLogger $ckoLogger
    ) {
    }

    /**
     * Build the MB WAY payment request
     *
     * @param CartInterface $quote
     * @param array $data validated APM data: country_code and number
     * @param float $amount
     * @param string $currency
     * @param string $reference order number
     * @param string $attemptKey idempotency key of the attempt
     * @return PaymentRequest
     * @throws LocalizedException when the currency is not EUR
     */
    public function build(
        CartInterface $quote,
        array $data,
        float $amount,
        string $currency,
        string $reference,
        string $attemptKey
    ): PaymentRequest {
        if ($currency !== self::CURRENCY) {
            throw new LocalizedException(__('MB WAY is only available for payments in euro.'));
        }

        $payment = new PaymentRequest();
        $payment->metadata = array_merge(
            ['methodId' => AlternativePaymentMethod::CODE],
            $this->apiHandler->getBaseMetadata(),
            [self::ATTEMPT_METADATA_KEY => $attemptKey]
        );
        $payment->currency = $currency;
        $payment->source = new RequestMbwaySource();
        $payment->capture = $this->config->needsAutoCapture();
        $payment->amount = $this->gatewayAmount->toMinorUnits($amount, $quote);
        $payment->reference = $reference;
        $payment->success_url = $this->config->getStoreUrl() . 'checkout_com/payment/verify';
        $payment->failure_url = $this->config->getStoreUrl() . 'checkout_com/payment/fail';

        $customer = $this->apiHandler->createCustomer($quote);
        $phone = new Phone();
        $phone->country_code = (string)$data['country_code'];
        $phone->number = (string)$data['number'];
        $customer->phone = $phone;
        $payment->customer = $customer;

        $payment->shipping = $this->apiHandler->createShippingAddress($quote);
        $payment->items = $this->apiHandler->createItems($quote);
        $payment->description = __('Payment request from %1', $this->config->getStoreName())->render();
        $payment->payment_type = 'Regular';
        $payment->processing_channel_id = $this->config->getValue('channel_id');

        return $payment;
    }

    /**
     * Build and send the MB WAY payment request
     *
     * @param CartInterface $quote
     * @param array $data
     * @param float $amount
     * @param string $currency
     * @param string $reference
     * @param string $attemptKey idempotency key of the attempt, also sent as the request's idempotency key
     * @return array the gateway response
     * @throws \Throwable when the request could not be built or sent
     */
    public function send(
        CartInterface $quote,
        array $data,
        float $amount,
        string $currency,
        string $reference,
        string $attemptKey
    ): array {
        $payment = $this->build($quote, $data, $amount, $currency, $reference, $attemptKey);
        $this->ckoLogger->additional($this->utilities->objectToArray($payment), 'payment');

        $api = $this->apiHandler->init(
            $this->storeManager->getStore($quote->getStoreId())->getCode(),
            ScopeInterface::SCOPE_STORE
        );
        $payments = $api->getCheckoutApi()->getPaymentsClient();

        try {
            return $payments->requestPayment($payment, $attemptKey);
        } catch (CheckoutApiException $e) {
            $status = $e->http_metadata !== null ? (int)$e->http_metadata->getStatusCode() : 0;

            if ($attemptKey === '' || !in_array($status, self::RESEND_HTTP_STATUSES, true)) {
                throw $e;
            }

            // The same logical charge with the same idempotency key: never a second payment
            $this->ckoLogger->additional('MB WAY payment request outcome unknown, resending with the same key', 'payment');

            return $payments->requestPayment($payment, $attemptKey);
        }
    }
}
