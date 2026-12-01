<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Plugin\Webhook;

use CheckoutCom\Magento2\Controller\Webhook\Callback;
use CheckoutCom\Magento2\Gateway\Config\Config;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptReconciler;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reconciles the payment attempt a Checkout.com webhook is about, after the gateway has processed the webhook
 *
 * The webhook is only a trigger: it must carry the gateway's private shared key, and the attempt is then moved
 * on from what an authenticated API lookup confirms (AttemptReconciler), never from the payload itself. The attempt
 * is found by the attempt key in the payment's metadata (`magebit_attempt`, also for a payment whose response was
 * lost and whose id the attempt therefore does not know) or by the payment id. An attempt whose place-order request
 * is still running is left to that request (its lease). Covers
 * payment_approved / payment_captured / payment_declined / payment_expired / payment_canceled for pending
 * payments, and payment_voided / payment_void_declined / payment_refunded / payment_refund_declined for a
 * requested reversal, including webhooks the gateway ignores because the order is already gone.
 */
class ReconcilePaymentAttemptPlugin
{
    /**
     * @param Config $config
     * @param AttemptStore $attemptStore
     * @param AttemptReconciler $reconciler
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly AttemptStore $attemptStore,
        private readonly AttemptReconciler $reconciler,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Reconcile the attempt of the webhook's payment
     *
     * @param Callback $subject
     * @param mixed $result
     * @return mixed
     */
    public function afterExecute(Callback $subject, $result)
    {
        try {
            $payload = json_decode((string)$subject->getRequest()->getContent(), true);
            $data = is_array($payload) && is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $paymentId = $data['payment_id'] ?? $data['id'] ?? null;
            $attemptKey = $data['metadata'][GatewayPayments::ATTEMPT_METADATA_KEY] ?? null;
            $paymentId = is_string($paymentId) ? $paymentId : '';
            $attemptKey = is_string($attemptKey) ? $attemptKey : '';

            if (($paymentId === '' && $attemptKey === '') || !$this->config->isValidAuth('psk')) {
                return $result;
            }

            $attempt = $this->attemptStore->getOpenByAttemptKey($attemptKey)
                ?? $this->attemptStore->getOpenByPaymentId($paymentId);

            if ($attempt !== null) {
                $this->reconciler->reconcile($attempt, false, null, $paymentId);
            }
        } catch (Throwable $e) {
            // Never change the gateway's answer to Checkout.com
            $this->logger->error('Checkout.com: payment attempt could not be reconciled from a webhook', [
                'error' => $e->getMessage(),
            ]);
        }

        return $result;
    }
}
