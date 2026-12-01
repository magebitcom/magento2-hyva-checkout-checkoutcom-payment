<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Attempt;

use Magebit\CheckoutComPayment\Model\Payment\PaymentReversal;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Moves a holding payment attempt on, using only what Checkout.com confirms through its API
 *
 * - requested (the payment response was lost or never came): the payments sent with the attempt's reference
 *   are looked up. A taken payment is reversed, a pending one keeps the hold, a refused one (or none at all once
 *   UNKNOWN_OUTCOME_GRACE_SECONDS have passed) releases it after the attempt's order is cleaned up.
 * - accepted (the order was never saved): a taken payment is reversed; a refused one releases the hold.
 * - placed (MB WAY, 3-D Secure): taken releases the hold as completed, refused as failed. The order is left to
 *   the gateway's own failed-payment handling.
 * - reversal_pending: the void/refund action is looked up. Approved: the order is cleaned up, then the cart is
 *   given back, then the hold is released. Declined: the hold stays and a critical entry asks for a manual
 *   reconciliation.
 *
 * Used before a new attempt for the same quote, by the MB WAY status page and on the webhook path.
 */
class AttemptReconciler
{
    /**
     * How long a payment whose response was lost must stay unfindable before it counts as never created
     */
    public const UNKNOWN_OUTCOME_GRACE_SECONDS = 300;

    /**
     * Key of the cart restore result added to a returned attempt
     */
    public const RESTORE_RESULT = 'restore_result';

    /**
     * @param AttemptStore $store
     * @param GatewayPayments $gatewayPayments
     * @param PaymentReversal $paymentReversal
     * @param FailedAttemptCleaner $cleaner
     * @param OrderRepositoryInterface $orderRepository
     * @param LoggerInterface $logger
     * @param int $reversalConfirmChecks how often to look up a just-requested reversal before leaving it pending
     * @param int $reversalConfirmDelayMs pause before each of those look-ups
     */
    public function __construct(
        private readonly AttemptStore $store,
        private readonly GatewayPayments $gatewayPayments,
        private readonly PaymentReversal $paymentReversal,
        private readonly FailedAttemptCleaner $cleaner,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly LoggerInterface $logger,
        private readonly int $reversalConfirmChecks = 2,
        private readonly int $reversalConfirmDelayMs = 1000
    ) {
    }

    /**
     * Look up a holding attempt at the gateway and apply what it confirms
     *
     * @param array $attempt
     * @param bool $inShopperSession whether the shopper's own request runs this (the cart can then be made the
     *                               session's cart again)
     * @return array the attempt as it is now
     */
    public function reconcile(array $attempt, bool $inShopperSession = true): array
    {
        try {
            return match ($attempt['state']) {
                AttemptStore::STATE_REQUESTED => $this->reconcileUnknownOutcome($attempt, $inShopperSession),
                AttemptStore::STATE_ACCEPTED => $this->reconcileAccepted($attempt, $inShopperSession),
                AttemptStore::STATE_PLACED => $this->reconcilePlaced($attempt),
                AttemptStore::STATE_REVERSAL_PENDING => $this->confirmReversal($attempt, $inShopperSession),
                default => $attempt,
            };
        } catch (Throwable $e) {
            $this->logger->error('Checkout.com: payment attempt could not be reconciled', [
                'attempt_id' => $attempt['attempt_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return $this->reload($attempt);
        }
    }

    /**
     * Ask the gateway to give back the payment of an attempt whose order failed, and confirm it if it can
     *
     * @param array $attempt in state accepted
     * @param string $status payment status the gateway reported
     * @param bool $inShopperSession
     * @return array the attempt as it is now: reversal_pending, reversed, unreconciled or cleanup_failed
     */
    public function reverse(array $attempt, string $status, bool $inShopperSession = true): array
    {
        $context = $this->getContext($attempt);
        $reversal = $this->paymentReversal->reverse(
            (string)$attempt['payment_id'],
            $status,
            (string)$attempt['reference'],
            (string)$attempt['idempotency_key']
        );

        if ($reversal['result'] !== PaymentReversal::RESULT_REQUESTED) {
            $this->store->transition(
                (int)$attempt['attempt_id'],
                [AttemptStore::STATE_ACCEPTED],
                AttemptStore::STATE_UNRECONCILED
            );
            $this->logger->critical(
                'Checkout.com: payment accepted but the order failed and the payment could not be voided or'
                . ' refunded. Reconcile it manually.',
                $context
            );

            return $this->reload($attempt);
        }

        $this->store->transition(
            (int)$attempt['attempt_id'],
            [AttemptStore::STATE_ACCEPTED],
            AttemptStore::STATE_REVERSAL_PENDING,
            ['reversal_action_id' => $reversal['action_id']]
        );
        $this->logger->warning(
            'Checkout.com: ' . $reversal['type'] . ' of the failed order\'s payment requested, waiting for'
            . ' its confirmation',
            $context + ['action_id' => $reversal['action_id']]
        );

        $attempt = $this->reload($attempt);

        for ($check = 0; $check < $this->reversalConfirmChecks; $check++) {
            if ($attempt['state'] !== AttemptStore::STATE_REVERSAL_PENDING) {
                break;
            }

            if ($this->reversalConfirmDelayMs > 0) {
                usleep($this->reversalConfirmDelayMs * 1000);
            }

            $attempt = $this->confirmReversal($attempt, $inShopperSession);
        }

        return $attempt;
    }

    /**
     * Reconcile an attempt whose payment response never arrived
     *
     * @param array $attempt
     * @param bool $inShopperSession
     * @return array
     */
    private function reconcileUnknownOutcome(array $attempt, bool $inShopperSession): array
    {
        $payments = $this->gatewayPayments->findByReference((string)$attempt['reference']);

        if ($payments === null) {
            return $attempt;
        }

        $pending = null;

        foreach ($payments as $payment) {
            $paymentId = (string)($payment['id'] ?? '');
            $owner = $this->store->findByPaymentId($paymentId);

            // A payment another attempt already accounts for is not this attempt's
            if ($paymentId === '' || ($owner !== null && (int)$owner['attempt_id'] !== (int)$attempt['attempt_id'])) {
                continue;
            }

            $status = (string)($payment['status'] ?? '');
            $outcome = GatewayPayments::classify($status);

            if ($outcome === GatewayPayments::OUTCOME_PAID) {
                // Taken although the shopper was told it could not be confirmed: give it back
                $this->logger->warning('Checkout.com: payment with a lost response was taken, reversing it', [
                    'payment_id' => $paymentId,
                ] + $this->getContext($attempt));
                $this->store->transition(
                    (int)$attempt['attempt_id'],
                    [AttemptStore::STATE_REQUESTED],
                    AttemptStore::STATE_ACCEPTED,
                    ['payment_id' => $paymentId]
                );

                return $this->reverse($this->reload($attempt), $status, $inShopperSession);
            }

            if ($outcome === GatewayPayments::OUTCOME_PENDING) {
                $pending = $paymentId;
            }
        }

        if ($pending !== null) {
            $this->store->transition(
                (int)$attempt['attempt_id'],
                [AttemptStore::STATE_REQUESTED],
                AttemptStore::STATE_REQUESTED,
                ['payment_id' => $pending]
            );

            return $this->reload($attempt);
        }

        if ($payments === [] && (int)($attempt['age_seconds'] ?? 0) < self::UNKNOWN_OUTCOME_GRACE_SECONDS) {
            // Not visible yet; a payment created moments ago may not be searchable
            return $attempt;
        }

        return $this->fail($attempt, $inShopperSession, true);
    }

    /**
     * Reconcile an attempt that was accepted but whose order was never saved
     *
     * @param array $attempt
     * @param bool $inShopperSession
     * @return array
     */
    private function reconcileAccepted(array $attempt, bool $inShopperSession): array
    {
        $details = $this->gatewayPayments->getDetails((string)$attempt['payment_id']);

        if ($details === null) {
            return $attempt;
        }

        return match (GatewayPayments::classify((string)$details['status'])) {
            GatewayPayments::OUTCOME_UNPAID => $this->fail($attempt, $inShopperSession, true),
            GatewayPayments::OUTCOME_PAID => $this->reverse($attempt, (string)$details['status'], $inShopperSession),
            default => $attempt,
        };
    }

    /**
     * Reconcile a placed attempt whose payment was still pending
     *
     * @param array $attempt
     * @return array
     */
    private function reconcilePlaced(array $attempt): array
    {
        $details = $this->gatewayPayments->getDetails((string)$attempt['payment_id']);

        if ($details === null) {
            return $attempt;
        }

        $outcome = GatewayPayments::classify((string)$details['status']);

        if ($outcome !== GatewayPayments::OUTCOME_PENDING) {
            $this->store->transition(
                (int)$attempt['attempt_id'],
                [AttemptStore::STATE_PLACED],
                $outcome === GatewayPayments::OUTCOME_PAID ? AttemptStore::STATE_COMPLETED : AttemptStore::STATE_FAILED
            );
        }

        return $this->reload($attempt);
    }

    /**
     * Confirm a requested void or refund
     *
     * @param array $attempt
     * @param bool $inShopperSession
     * @return array
     */
    private function confirmReversal(array $attempt, bool $inShopperSession): array
    {
        $paymentId = (string)$attempt['payment_id'];
        $actionId = (string)($attempt['reversal_action_id'] ?? '');
        $outcome = $actionId !== ''
            ? $this->gatewayPayments->getActionOutcome($paymentId, $actionId)
            : GatewayPayments::OUTCOME_PENDING;

        if ($outcome === GatewayPayments::OUTCOME_PENDING) {
            // The action list may lag behind the payment status
            $details = $this->gatewayPayments->getDetails($paymentId);

            if ($details !== null && in_array($details['status'], ['Voided', 'Refunded'], true)) {
                $outcome = GatewayPayments::OUTCOME_UNPAID;
            }
        }

        if ($outcome === GatewayPayments::OUTCOME_PAID) {
            $this->store->transition(
                (int)$attempt['attempt_id'],
                [AttemptStore::STATE_REVERSAL_PENDING],
                AttemptStore::STATE_UNRECONCILED
            );
            $this->logger->critical(
                'Checkout.com: the void or refund of a failed order\'s payment was declined. Reconcile it manually.',
                $this->getContext($attempt) + ['action_id' => $actionId]
            );

            return $this->reload($attempt);
        }

        if ($outcome !== GatewayPayments::OUTCOME_UNPAID) {
            return $attempt;
        }

        return $this->cleanUp(
            $attempt,
            [AttemptStore::STATE_REVERSAL_PENDING],
            AttemptStore::STATE_REVERSED,
            $inShopperSession
        );
    }

    /**
     * Release an attempt whose payment is confirmed not taken
     *
     * @param array $attempt
     * @param bool $inShopperSession
     * @param bool $cleanUpOrder whether the attempt's order (created by this module) is to be cleaned up
     * @return array
     */
    private function fail(array $attempt, bool $inShopperSession, bool $cleanUpOrder): array
    {
        if ($cleanUpOrder && !empty($attempt['order_id'])) {
            return $this->cleanUp(
                $attempt,
                [$attempt['state']],
                AttemptStore::STATE_FAILED,
                $inShopperSession
            );
        }

        $this->store->transition((int)$attempt['attempt_id'], [$attempt['state']], AttemptStore::STATE_FAILED);

        return $this->reload($attempt);
    }

    /**
     * Clean up the attempt's order, then its cart, then release it; keep it on hold when the cleanup fails
     *
     * @param array $attempt
     * @param string[] $fromStates
     * @param string $toState
     * @param bool $inShopperSession
     * @return array
     */
    private function cleanUp(array $attempt, array $fromStates, string $toState, bool $inShopperSession): array
    {
        $attemptId = (int)$attempt['attempt_id'];

        // Only one request cleans up
        if (!$this->store->transition($attemptId, $fromStates, AttemptStore::STATE_CLEANING)) {
            return $this->reload($attempt);
        }

        try {
            $restoreResult = $this->cleaner->cleanup(
                (int)$attempt['quote_id'],
                $this->loadOrder($attempt),
                $inShopperSession
            );
        } catch (Throwable $e) {
            $this->store->transition($attemptId, [AttemptStore::STATE_CLEANING], AttemptStore::STATE_CLEANUP_FAILED);
            $this->logger->critical(
                'Checkout.com: the order of a payment that was not taken could not be cancelled; the order and'
                . ' cart are kept on hold. Reconcile them manually.',
                $this->getContext($attempt) + ['error' => $e->getMessage()]
            );

            return $this->reload($attempt);
        }

        $this->store->transition($attemptId, [AttemptStore::STATE_CLEANING], $toState);

        return [self::RESTORE_RESULT => $restoreResult] + $this->reload($attempt);
    }

    /**
     * Load the attempt's order, when it still exists
     *
     * @param array $attempt
     * @return OrderInterface|null
     */
    private function loadOrder(array $attempt): ?OrderInterface
    {
        if (empty($attempt['order_id'])) {
            return null;
        }

        try {
            $order = $this->orderRepository->get((int)$attempt['order_id']);
        } catch (LocalizedException) {
            // Covers NoSuchEntityException: e.g. the gateway already deleted it on the void webhook
            return null;
        }

        return (int)$order->getQuoteId() === (int)$attempt['quote_id'] ? $order : null;
    }

    /**
     * Reload an attempt
     *
     * @param array $attempt
     * @return array
     */
    private function reload(array $attempt): array
    {
        return $this->store->get((int)$attempt['attempt_id']) ?? $attempt;
    }

    /**
     * Get the log context of an attempt
     *
     * @param array $attempt
     * @return array
     */
    private function getContext(array $attempt): array
    {
        return [
            'attempt_id' => $attempt['attempt_id'] ?? null,
            'payment_id' => $attempt['payment_id'] ?? null,
            'reference' => $attempt['reference'] ?? null,
            'quote_id' => isset($attempt['quote_id']) ? (int)$attempt['quote_id'] : null,
            'order_increment' => $attempt['increment_id'] ?? null,
        ];
    }
}
