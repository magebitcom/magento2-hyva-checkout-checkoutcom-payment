<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Attempt;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Background and operator reconciliation of holding attempts
 *
 * - reconcileDue(): re-runs the reconciler for holding attempts that no request owns and that have not changed for
 *   MIN_IDLE_SECONDS, in a bounded batch. An attempt that stays holding is checked again later with a growing delay
 *   (BASE_BACKOFF_SECONDS doubled per check, at most MAX_BACKOFF_SECONDS). This picks up lost webhooks, a void
 *   whose response was lost, a crashed cleanup and a reversal that stopped after its claim.
 * - release(): an operator's release of an attempt that stays on hold, only after the gateway and the order tables
 *   show that no payment of it is taken or pending and that no order carries one.
 */
class AttemptMaintenance
{
    /**
     * How long an attempt must be unchanged before the background check takes it
     */
    public const MIN_IDLE_SECONDS = 600;

    /**
     * Default batch size of one background run
     */
    public const BATCH_SIZE = 50;

    /**
     * First delay between two background checks of an attempt that stays holding
     */
    public const BASE_BACKOFF_SECONDS = 600;

    /**
     * Longest delay between two background checks
     */
    public const MAX_BACKOFF_SECONDS = 21600;

    /**
     * States an operator may release once verified (the others are settled by the gateway's answers)
     */
    private const RELEASABLE_STATES = [
        AttemptStore::STATE_REQUESTED,
        AttemptStore::STATE_NEEDS_RECONCILIATION,
        AttemptStore::STATE_UNRECONCILED,
        AttemptStore::STATE_CLEANUP_FAILED,
    ];

    /**
     * @param AttemptStore $store
     * @param AttemptReconciler $reconciler
     * @param GatewayPayments $gatewayPayments
     * @param AttemptOrders $attemptOrders
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AttemptStore $store,
        private readonly AttemptReconciler $reconciler,
        private readonly GatewayPayments $gatewayPayments,
        private readonly AttemptOrders $attemptOrders,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Reconcile the holding attempts due for a background check
     *
     * @param int $limit
     * @return array<string, int> number of attempts per resulting state
     */
    public function reconcileDue(int $limit = self::BATCH_SIZE): array
    {
        $result = [];

        foreach ($this->store->getDueForReconciliation(self::MIN_IDLE_SECONDS, max(1, $limit)) as $attempt) {
            $state = $this->reconcileOne($attempt);
            $result[$state] = ($result[$state] ?? 0) + 1;
        }

        return $result;
    }

    /**
     * Reconcile one attempt and schedule its next check while it stays holding
     *
     * @param array $attempt
     * @return string the resulting state
     */
    public function reconcileOne(array $attempt): string
    {
        $attemptId = (int)$attempt['attempt_id'];

        try {
            $attempt = $this->reconciler->reconcile($attempt, false);
        } catch (Throwable $e) {
            $this->logger->error('Checkout.com: background reconciliation of a payment attempt failed', [
                'attempt_id' => $attemptId,
                'error' => $e->getMessage(),
            ]);
        }

        if (AttemptStore::isHolding($attempt)) {
            $this->store->scheduleRecheck($attemptId, self::getBackoffSeconds((int)($attempt['check_count'] ?? 0)));
        }

        return (string)$attempt['state'];
    }

    /**
     * Get the delay before the next background check
     *
     * @param int $checkCount checks done so far
     * @return int
     */
    public static function getBackoffSeconds(int $checkCount): int
    {
        return (int)min(self::MAX_BACKOFF_SECONDS, self::BASE_BACKOFF_SECONDS * (2 ** min(max(0, $checkCount), 10)));
    }

    /**
     * Release an attempt that stays on hold, after verifying the gateway and the orders
     *
     * @param int $attemptId
     * @return array{released: bool, state: string, reason: string}
     */
    public function release(int $attemptId): array
    {
        $attempt = $this->store->get($attemptId);

        if ($attempt === null) {
            return ['released' => false, 'state' => '', 'reason' => 'No such attempt.'];
        }

        if (AttemptStore::isHolding($attempt)) {
            // Whatever the gateway can settle on its own is settled first
            $attempt = $this->reconciler->reconcile($attempt, false);
        }

        $refusal = $this->getReleaseRefusal($attempt);

        if ($refusal !== null) {
            return ['released' => false, 'state' => (string)$attempt['state'], 'reason' => $refusal];
        }

        $attempt = $this->reconciler->release($attempt);
        $released = !AttemptStore::isHolding($attempt);

        if ($released) {
            $this->logger->warning('Checkout.com: payment attempt released by an operator after verification', [
                'attempt_id' => $attemptId,
                'state' => $attempt['state'],
            ]);
        }

        return [
            'released' => $released,
            'state' => (string)$attempt['state'],
            'reason' => $released ? 'Released.' : 'The cleanup did not complete; see the log.',
        ];
    }

    /**
     * Get why an attempt must not be released, or null when it may be
     *
     * @param array $attempt
     * @return string|null
     */
    private function getReleaseRefusal(array $attempt): ?string
    {
        if (!AttemptStore::isHolding($attempt)) {
            return 'The attempt does not hold its cart (state ' . $attempt['state'] . ').';
        }

        if (AttemptStore::isLeasedByOther($attempt, null)) {
            return 'Its place-order request is still running.';
        }

        if (!in_array($attempt['state'], self::RELEASABLE_STATES, true)) {
            return 'Its outcome is still being settled with Checkout.com (state ' . $attempt['state'] . ').';
        }

        $storeId = (int)$attempt['store_id'];
        $paymentIds = array_filter([(string)($attempt['payment_id'] ?? '')]);
        $found = $this->gatewayPayments->findByReference((string)$attempt['reference'], $storeId);

        if ($found === null && (string)$attempt['reference'] !== '') {
            return 'The payments with its reference could not be looked up.';
        }

        foreach ($found ?? [] as $payment) {
            $paymentIds[] = (string)($payment['id'] ?? '');
        }

        $paymentIds = array_values(array_unique(array_filter($paymentIds)));

        foreach ($paymentIds as $paymentId) {
            $recordedBy = $this->store->findByPaymentId($paymentId);

            if ($recordedBy !== null && (int)$recordedBy['attempt_id'] !== (int)$attempt['attempt_id']) {
                continue;
            }

            $details = $this->gatewayPayments->getDetails($paymentId, $storeId);

            if ($details === null) {
                return 'Payment ' . $paymentId . ' could not be looked up.';
            }

            if (!GatewayPayments::isGivenBack($details)
                && GatewayPayments::classifyDetails($details) !== GatewayPayments::OUTCOME_UNPAID
            ) {
                return 'Payment ' . $paymentId . ' is ' . $details['status']
                    . '; void or refund it in the Checkout.com dashboard first.';
            }
        }

        foreach ($this->attemptOrders->findLiveOrders((int)$attempt['quote_id'], [(string)$attempt['reference']]) as $order) {
            if (array_intersect($paymentIds, $order['payment_ids']) !== []) {
                return 'Order ' . $order['increment_id'] . ' carries its payment.';
            }
        }

        return null;
    }
}
