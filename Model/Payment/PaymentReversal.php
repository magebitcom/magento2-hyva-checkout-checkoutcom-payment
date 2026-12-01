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
 * Asks the gateway to give back a payment it accepted for an order that could then not be completed
 *
 * Uses the Checkout.com API client the way checkoutcom/magento2 does in ApiHandlerService::voidOrder() and
 * refundOrder(): the authorisation is voided, and a payment that was already captured (or whose void is
 * refused) is refunded in full. Checkout.com answers both with HTTP 202: the request is accepted, not done. The
 * result therefore only says whether a reversal was requested, with its action id; it is confirmed later from
 * the payment's actions (webhook path or status lookup). Every request carries an idempotency key derived from
 * the attempt, so a repeated request cannot reverse twice. The API client is initialised with the credentials of
 * the attempt's own store, whatever store the current request (webhook, cron, console) runs in.
 */
class PaymentReversal
{
    /**
     * The gateway accepted the void or refund request; its outcome is not known yet
     */
    public const RESULT_REQUESTED = 'requested';

    /**
     * Neither a void nor a refund could be requested
     */
    public const RESULT_FAILED = 'failed';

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
     * Request a void of the payment, or a full refund when it was captured or the void is refused
     *
     * @param string $paymentId gateway payment id
     * @param string $status payment status the gateway returned when it accepted the payment
     * @param string $reference payment reference (order number)
     * @param string $idempotencyKey idempotency key of the attempt
     * @param int|null $storeId the attempt's store; null for the current store
     * @return array{result: string, type: string|null, action_id: string|null}
     */
    public function reverse(
        string $paymentId,
        string $status,
        string $reference,
        string $idempotencyKey,
        ?int $storeId = null
    ): array {
        $failed = ['result' => self::RESULT_FAILED, 'type' => null, 'action_id' => null];

        if ($paymentId === '') {
            return $failed;
        }

        try {
            $api = $this->apiHandler->init(
                $this->storeManager->getStore($storeId)->getCode(),
                ScopeInterface::SCOPE_STORE
            );
            $payments = $api->getCheckoutApi()->getPaymentsClient();
        } catch (Throwable $e) {
            $this->logFailure('init', $paymentId, $reference, $e);
            return $failed;
        }

        if ($status !== self::STATUS_CAPTURED) {
            try {
                $request = new VoidRequest();
                $request->reference = $reference;
                $response = $payments->voidPayment($paymentId, $request, $idempotencyKey . '-void');

                if (is_array($response) && $api->isValidResponse($response)) {
                    return [
                        'result' => self::RESULT_REQUESTED,
                        'type' => 'void',
                        'action_id' => isset($response['action_id']) ? (string)$response['action_id'] : null,
                    ];
                }
            } catch (Throwable $e) {
                $this->logFailure('void', $paymentId, $reference, $e);
            }
        }

        // Captured in the meantime (e.g. automatic capture), or captured from the start: refund in full
        try {
            $request = new RefundRequest();
            $request->reference = $reference;
            $response = $payments->refundPayment($paymentId, $request, $idempotencyKey . '-refund');

            if (is_array($response) && $api->isValidResponse($response)) {
                return [
                    'result' => self::RESULT_REQUESTED,
                    'type' => 'refund',
                    'action_id' => isset($response['action_id']) ? (string)$response['action_id'] : null,
                ];
            }
        } catch (Throwable $e) {
            $this->logFailure('refund', $paymentId, $reference, $e);
        }

        return $failed;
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
