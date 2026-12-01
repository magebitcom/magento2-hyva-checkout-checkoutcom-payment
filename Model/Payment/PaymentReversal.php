<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Payment;

use Checkout\Payments\RefundRequest;
use Checkout\Payments\VoidRequest;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Gives back a payment the gateway accepted for an order that could then not be completed
 *
 * Uses the Checkout.com API client the way checkoutcom/magento2 does in ApiHandlerService::voidOrder() and
 * refundOrder(): the authorisation is voided, and a payment that was already captured is refunded in full.
 */
class PaymentReversal
{
    /**
     * Gateway payment status of a captured payment
     */
    private const STATUS_CAPTURED = 'Captured';

    /**
     * @param ApiHandlerService $apiHandler
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ApiHandlerService $apiHandler,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Void the payment, or refund it when it was captured
     *
     * @param string $paymentId gateway payment id
     * @param string $status payment status the gateway returned when it accepted the payment
     * @param string $reference payment reference (order number)
     * @return bool whether the gateway accepted the void or refund
     */
    public function reverse(string $paymentId, string $status, string $reference): bool
    {
        if ($paymentId === '') {
            return false;
        }

        try {
            $api = $this->apiHandler->init($this->storeManager->getStore()->getCode(), ScopeInterface::SCOPE_STORE);
            $payments = $api->getCheckoutApi()->getPaymentsClient();
        } catch (Throwable $e) {
            $this->logFailure('init', $paymentId, $reference, $e);
            return false;
        }

        if ($status !== self::STATUS_CAPTURED) {
            try {
                $request = new VoidRequest();
                $request->reference = $reference;
                $response = $payments->voidPayment($paymentId, $request);

                if (is_array($response) && $api->isValidResponse($response)) {
                    return true;
                }
            } catch (Throwable $e) {
                $this->logFailure('void', $paymentId, $reference, $e);
            }
        }

        // Captured in the meantime (e.g. automatic capture), or captured from the start: refund in full
        try {
            $request = new RefundRequest();
            $request->reference = $reference;
            $response = $payments->refundPayment($paymentId, $request);

            return is_array($response) && $api->isValidResponse($response);
        } catch (Throwable $e) {
            $this->logFailure('refund', $paymentId, $reference, $e);
        }

        return false;
    }

    /**
     * Log a failed reversal step
     *
     * @param string $step
     * @param string $paymentId
     * @param string $reference
     * @param Throwable $exception
     * @return void
     */
    private function logFailure(string $step, string $paymentId, string $reference, Throwable $exception): void
    {
        $this->logger->error('Checkout.com: payment ' . $step . ' failed', [
            'payment_id' => $paymentId,
            'reference' => $reference,
            'error' => $exception->getMessage(),
        ]);
    }
}
