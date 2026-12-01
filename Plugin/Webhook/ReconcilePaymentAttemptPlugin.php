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
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reconciles the payment attempt a Checkout.com webhook is about, after the gateway has processed the webhook
 *
 * The webhook is only a trigger: it must carry the gateway's private shared key, and the attempt is then moved
 * on from what an authenticated API lookup confirms (AttemptReconciler), never from the payload itself. Covers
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
            $paymentId = is_array($payload)
                ? ($payload['data']['payment_id'] ?? $payload['data']['id'] ?? null)
                : null;

            if (!is_string($paymentId) || $paymentId === '' || !$this->config->isValidAuth('psk')) {
                return $result;
            }

            $attempt = $this->attemptStore->getOpenByPaymentId($paymentId);

            if ($attempt !== null) {
                $this->reconciler->reconcile($attempt, false);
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
