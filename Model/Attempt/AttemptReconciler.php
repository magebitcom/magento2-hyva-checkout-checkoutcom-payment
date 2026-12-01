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
 * Rules that hold for every path (shopper request, status page, webhook, cron, console):
 * - An attempt whose place-order request still holds a live lease is left alone; only that request may act on it.
 * - Every side effect (void/refund, order cleanup, cart restore) happens only after this request won a
 *   compare-and-set claim on the attempt's state; a request that loses the claim does nothing.
 * - Before a void or refund is sent, the database is checked for a live order of the attempt's quote or with the
 *   attempt's or payment's reference. An order that carries the payment makes the attempt completed; any other live
 *   order (except the failed order of the owning request itself) stops the reversal for a manual reconciliation.
 * - A payment is only acted on when its authenticated details prove it is this attempt's (the `magebit_attempt`
 *   metadata, or reference + amount + currency + requested after the attempt started).
 * - A hold is never released because a lookup found nothing: the attempt goes to needs_reconciliation.
 *
 * States:
 * - requested / needs_reconciliation: the payments of the attempt (its payment id, the payments sent with its
 *   reference) are looked up. A taken payment is reversed, a pending one keeps the hold, refused ones release it after
 *   the attempt's order is cleaned up; nothing proven to be the attempt's keeps the hold as needs_reconciliation.
 * - accepted (the order was never saved): taken -> reversed (subject to the order check); refused -> released.
 * - placed (MB WAY, 3-D Secure): taken -> completed; a terminal unpaid outcome with nothing captured -> the order is
 *   cancelled/deleted and verified, then the cart is given back, then the hold is released.
 * - reversing (stale): the reversal is sent again with the same idempotency keys.
 * - reversal_pending / unreconciled: the reversal is confirmed from the action list or the payment's status.
 * - cleaning (stale) / cleanup_failed: the cleanup is run again.
 */
class AttemptReconciler
{
    /**
     * How long a payment whose response was lost must stay unfindable before the attempt needs reconciliation
     */
    public const UNKNOWN_OUTCOME_GRACE_SECONDS = 300;

    /**
     * After how long a claimed step (reversing, cleaning) whose request did not finish is taken up again
     */
    public const STALE_CLAIM_SECONDS = 300;

    /**
     * Key of the cart restore result added to a returned attempt, only for the request that did the cleanup
     */
    public const RESTORE_RESULT = 'restore_result';

    /**
     * Owner token of the request this reconciler currently acts for, when it owns the attempt
     *
     * @var string|null
     */
    private ?string $ownerToken = null;

    /**
     * @param AttemptStore $store
     * @param GatewayPayments $gatewayPayments
     * @param PaymentReversal $paymentReversal
     * @param FailedAttemptCleaner $cleaner
     * @param OrderRepositoryInterface $orderRepository
     * @param AttemptOrders $attemptOrders
     * @param StoreScope $storeScope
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
        private readonly AttemptOrders $attemptOrders,
        private readonly StoreScope $storeScope,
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
     * @param string|null $ownerToken the calling request's owner token, when it is the request placing the attempt
     * @param string $hintPaymentId a payment id that may be the attempt's (e.g. from a webhook); only acted on when
     *                              its authenticated details prove it is the attempt's
     * @return array the attempt as it is now
     */
    public function reconcile(
        array $attempt,
        bool $inShopperSession = true,
        ?string $ownerToken = null,
        string $hintPaymentId = ''
    ): array {
        if (empty($attempt['attempt_id']) || AttemptStore::isLeasedByOther($attempt, $ownerToken)) {
            // The placing request is still running: it alone decides until its lease expires
            return $attempt;
        }

        return $this->asOwner($ownerToken, fn () => $this->inStore($attempt, fn () => match ($attempt['state']) {
            AttemptStore::STATE_REQUESTED,
            AttemptStore::STATE_NEEDS_RECONCILIATION => $this->reconcileUnknownOutcome(
                $attempt,
                $inShopperSession,
                $hintPaymentId
            ),
            AttemptStore::STATE_ACCEPTED => $this->reconcileAccepted($attempt, $inShopperSession),
            AttemptStore::STATE_PLACED => $this->reconcilePlaced($attempt, $inShopperSession),
            AttemptStore::STATE_REVERSING => $this->resumeReversal($attempt, $inShopperSession),
            AttemptStore::STATE_REVERSAL_PENDING => $this->confirmReversal($attempt, $inShopperSession),
            AttemptStore::STATE_UNRECONCILED => $this->recheckUnreconciled($attempt, $inShopperSession),
            AttemptStore::STATE_CLEANING => $this->cleanUp(
                $attempt,
                [AttemptStore::STATE_CLEANING],
                $this->getCleanupTarget($attempt),
                $inShopperSession,
                self::STALE_CLAIM_SECONDS
            ),
            AttemptStore::STATE_CLEANUP_FAILED => $this->cleanUp(
                $attempt,
                [AttemptStore::STATE_CLEANUP_FAILED],
                $this->getCleanupTarget($attempt),
                $inShopperSession
            ),
            default => $attempt,
        }));
    }

    /**
     * Give back the payment of an accepted attempt whose order failed, and confirm it if it can
     *
     * @param array $attempt in state accepted
     * @param string $status payment status the gateway reported
     * @param bool $inShopperSession
     * @param string|null $ownerToken the calling request's owner token, when it is the request placing the attempt
     * @param array $details authenticated payment details, when they were looked up
     * @return array the attempt as it is now
     */
    public function reverse(
        array $attempt,
        string $status,
        bool $inShopperSession = true,
        ?string $ownerToken = null,
        array $details = []
    ): array {
        if (AttemptStore::isLeasedByOther($attempt, $ownerToken)) {
            return $attempt;
        }

        return $this->asOwner($ownerToken, fn () => $this->inStore($attempt, function () use (
            $attempt,
            $status,
            $inShopperSession,
            $details
        ) {
            // Claim the reversal before anything is sent: only one request ever sends it
            if (!$this->store->transition(
                (int)$attempt['attempt_id'],
                [AttemptStore::STATE_ACCEPTED],
                AttemptStore::STATE_REVERSING,
                [],
                $this->ownerToken
            )) {
                return $this->reload($attempt);
            }

            return $this->sendReversal($this->reload($attempt), $status, $details, $inShopperSession);
        }));
    }

    /**
     * Release a holding attempt for an operator, after AttemptMaintenance verified that no payment of it is taken
     * or pending and that no order carries one
     *
     * Runs the same claimed cleanup as any confirmed unpaid outcome: the order is cancelled or deleted and verified
     * first, then the cart is given back (not attached to any session), then the hold is released.
     *
     * @param array $attempt
     * @return array the attempt as it is now
     */
    public function release(array $attempt): array
    {
        if (!AttemptStore::isHolding($attempt) || AttemptStore::isLeasedByOther($attempt, null)) {
            return $attempt;
        }

        return $this->asOwner(null, fn () => $this->inStore($attempt, fn () => $this->cleanUp(
            $attempt,
            [(string)$attempt['state']],
            $this->getCleanupTarget($attempt),
            false
        )));
    }

    /**
     * Send the void or refund of a claimed (reversing) attempt, after checking no live order could be hit
     *
     * @param array $attempt in state reversing
     * @param string $status
     * @param array $details
     * @param bool $inShopperSession
     * @return array
     */
    private function sendReversal(array $attempt, string $status, array $details, bool $inShopperSession): array
    {
        $attemptId = (int)$attempt['attempt_id'];
        $context = $this->getContext($attempt);

        if ($this->stopForLiveOrder($attempt, $details, AttemptStore::STATE_REVERSING)) {
            return $this->reload($attempt);
        }

        $reversal = $this->paymentReversal->reverse(
            (string)$attempt['payment_id'],
            $status,
            (string)$attempt['reference'],
            (string)$attempt['idempotency_key'],
            (int)$attempt['store_id']
        );

        if ($reversal['result'] !== PaymentReversal::RESULT_REQUESTED) {
            $this->store->transition(
                $attemptId,
                [AttemptStore::STATE_REVERSING],
                AttemptStore::STATE_UNRECONCILED,
                [],
                $this->ownerToken
            );
            $this->logger->critical(
                'Checkout.com: payment accepted but the order failed and the payment could not be voided or'
                . ' refunded. It is re-checked automatically; reconcile it if it stays unreconciled.',
                $context
            );

            return $this->reload($attempt);
        }

        $this->store->transition(
            $attemptId,
            [AttemptStore::STATE_REVERSING],
            AttemptStore::STATE_REVERSAL_PENDING,
            ['reversal_action_id' => $reversal['action_id']],
            $this->ownerToken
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
     * Stop a claimed reversal when a live order could be hit by it
     *
     * An order that carries the payment is the payment's order: the attempt is completed. Any other live order of
     * the quote or with the reference (other than the failed order of the request that owns the attempt) needs a
     * manual decision: the attempt goes to needs_reconciliation.
     *
     * @param array $attempt
     * @param array $details
     * @param string $fromState
     * @return bool whether the reversal must not be sent
     */
    private function stopForLiveOrder(array $attempt, array $details, string $fromState): bool
    {
        $paymentId = (string)($attempt['payment_id'] ?? '');
        $ownFailedOrder = $this->ownsAttempt($attempt) ? (int)($attempt['order_id'] ?? 0) : 0;
        $orders = array_filter(
            $this->attemptOrders->findLiveOrders(
                (int)$attempt['quote_id'],
                [(string)$attempt['reference'], (string)($details['reference'] ?? '')]
            ),
            static fn (array $order) => $order['entity_id'] !== $ownFailedOrder
        );

        if ($orders === []) {
            return false;
        }

        foreach ($orders as $order) {
            if ($paymentId !== '' && in_array($paymentId, $order['payment_ids'], true)) {
                $this->store->transition(
                    (int)$attempt['attempt_id'],
                    [$fromState],
                    AttemptStore::STATE_COMPLETED,
                    ['order_id' => $order['entity_id'], 'increment_id' => $order['increment_id']],
                    $this->ownerToken
                );
                $this->logger->warning('Checkout.com: the payment belongs to a saved order; it is not reversed', [
                    'order_increment' => $order['increment_id'],
                ] + $this->getContext($attempt));

                return true;
            }
        }

        $this->store->transition(
            (int)$attempt['attempt_id'],
            [$fromState],
            AttemptStore::STATE_NEEDS_RECONCILIATION,
            [],
            $this->ownerToken
        );
        $this->logger->critical(
            'Checkout.com: a payment of a failed attempt was not reversed because a live order exists for its cart'
            . ' or reference. Reconcile it manually.',
            $this->getContext($attempt) + ['orders' => array_column($orders, 'increment_id')]
        );

        return true;
    }

    /**
     * Reconcile an attempt whose payment response never arrived, or whose payment could not be identified yet
     *
     * @param array $attempt
     * @param bool $inShopperSession
     * @param string $hintPaymentId
     * @return array
     */
    private function reconcileUnknownOutcome(array $attempt, bool $inShopperSession, string $hintPaymentId): array
    {
        $state = (string)$attempt['state'];
        $candidates = [$hintPaymentId];

        if (!empty($attempt['payment_id'])) {
            $candidates[] = (string)$attempt['payment_id'];
        }

        $found = $this->gatewayPayments->findByReference((string)$attempt['reference'], (int)$attempt['store_id']);
        $lookupFailed = $found === null;

        foreach ($found ?? [] as $payment) {
            $candidates[] = (string)($payment['id'] ?? '');
        }

        $owned = [];

        foreach (array_unique(array_filter($candidates)) as $paymentId) {
            $recordedBy = $this->store->findByPaymentId($paymentId);

            // A payment another attempt already accounts for is not this attempt's
            if ($recordedBy !== null && (int)$recordedBy['attempt_id'] !== (int)$attempt['attempt_id']) {
                continue;
            }

            $details = $this->gatewayPayments->getDetails($paymentId, (int)$attempt['store_id']);

            if ($details === null) {
                $lookupFailed = true;
                continue;
            }

            if (!GatewayPayments::isOwnedBy($details, $attempt)) {
                $this->logger->warning('Checkout.com: a payment with the attempt\'s reference is not the attempt\'s', [
                    'candidate_payment_id' => $paymentId,
                ] + $this->getContext($attempt));
                continue;
            }

            $owned[$paymentId] = $details;
        }

        foreach ($owned as $paymentId => $details) {
            if (GatewayPayments::classifyDetails($details) === GatewayPayments::OUTCOME_PAID) {
                // Taken although the shopper was told it could not be confirmed: give it back
                $this->logger->warning('Checkout.com: payment with a lost response was taken, reversing it', [
                    'found_payment_id' => $paymentId,
                ] + $this->getContext($attempt));

                if (!$this->store->transition(
                    (int)$attempt['attempt_id'],
                    [$state],
                    AttemptStore::STATE_ACCEPTED,
                    ['payment_id' => $paymentId],
                    $this->ownerToken
                )) {
                    return $this->reload($attempt);
                }

                return $this->reverse(
                    $this->reload($attempt),
                    (string)$details['status'],
                    $inShopperSession,
                    $this->ownerToken,
                    $details
                );
            }
        }

        foreach ($owned as $paymentId => $details) {
            if (GatewayPayments::classifyDetails($details) === GatewayPayments::OUTCOME_PENDING) {
                $this->store->transition(
                    (int)$attempt['attempt_id'],
                    [$state],
                    AttemptStore::STATE_REQUESTED,
                    ['payment_id' => $paymentId],
                    $this->ownerToken
                );

                return $this->reload($attempt);
            }
        }

        if ($owned !== [] && !$lookupFailed) {
            // Every payment of this attempt is confirmed refused
            return $this->fail($attempt, $inShopperSession);
        }

        if ($lookupFailed
            || ($state === AttemptStore::STATE_REQUESTED
                && (int)($attempt['age_seconds'] ?? 0) < self::UNKNOWN_OUTCOME_GRACE_SECONDS)
        ) {
            // Not known yet: a payment created moments ago may not be searchable
            return $this->reload($attempt);
        }

        if ($state === AttemptStore::STATE_REQUESTED) {
            $this->store->transition(
                (int)$attempt['attempt_id'],
                [AttemptStore::STATE_REQUESTED],
                AttemptStore::STATE_NEEDS_RECONCILIATION,
                [],
                $this->ownerToken
            );
            $this->logger->critical(
                'Checkout.com: no payment of an attempt with an unknown outcome could be found or identified; the'
                . ' cart stays on hold. It is re-checked automatically; reconcile it in the Checkout.com dashboard'
                . ' and release it with bin/magento checkoutcom:attempt:reconcile if no payment was taken.',
                $this->getContext($attempt)
            );
        }

        return $this->reload($attempt);
    }

    /**
     * Reconcile an attempt that was accepted but whose order was never recorded as saved
     *
     * @param array $attempt
     * @param bool $inShopperSession
     * @return array
     */
    private function reconcileAccepted(array $attempt, bool $inShopperSession): array
    {
        $details = $this->gatewayPayments->getDetails((string)$attempt['payment_id'], (int)$attempt['store_id']);

        if ($details === null) {
            return $attempt;
        }

        return match (GatewayPayments::classifyDetails($details)) {
            GatewayPayments::OUTCOME_UNPAID => $this->fail($attempt, $inShopperSession),
            GatewayPayments::OUTCOME_PAID => $this->reverse(
                $attempt,
                (string)$details['status'],
                $inShopperSession,
                $this->ownerToken,
                $details
            ),
            default => $attempt,
        };
    }

    /**
     * Reconcile a placed attempt whose payment was pending
     *
     * @param array $attempt
     * @param bool $inShopperSession
     * @return array
     */
    private function reconcilePlaced(array $attempt, bool $inShopperSession): array
    {
        $details = $this->gatewayPayments->getDetails((string)$attempt['payment_id'], (int)$attempt['store_id']);

        if ($details === null) {
            return $attempt;
        }

        $outcome = GatewayPayments::classifyDetails($details);

        if ($outcome === GatewayPayments::OUTCOME_PAID) {
            $this->store->transition(
                (int)$attempt['attempt_id'],
                [AttemptStore::STATE_PLACED],
                AttemptStore::STATE_COMPLETED,
                [],
                $this->ownerToken
            );

            return $this->reload($attempt);
        }

        if ($outcome === GatewayPayments::OUTCOME_UNPAID) {
            // Confirmed unpaid: the order is cancelled and verified before the cart is given back
            return $this->cleanUp(
                $attempt,
                [AttemptStore::STATE_PLACED],
                AttemptStore::STATE_FAILED,
                $inShopperSession
            );
        }

        return $attempt;
    }

    /**
     * Take up a reversal whose request stopped after claiming it
     *
     * @param array $attempt
     * @param bool $inShopperSession
     * @return array
     */
    private function resumeReversal(array $attempt, bool $inShopperSession): array
    {
        if ((int)($attempt['idle_seconds'] ?? 0) < self::STALE_CLAIM_SECONDS) {
            return $attempt;
        }

        $details = $this->gatewayPayments->getDetails((string)$attempt['payment_id'], (int)$attempt['store_id']);

        if ($details === null) {
            return $attempt;
        }

        if (GatewayPayments::isGivenBack($details)) {
            return $this->cleanUp(
                $attempt,
                [AttemptStore::STATE_REVERSING],
                AttemptStore::STATE_REVERSED,
                $inShopperSession,
                self::STALE_CLAIM_SECONDS
            );
        }

        // Claim it again (only after it went stale), then send it again with the same idempotency keys
        if (!$this->store->transition(
            (int)$attempt['attempt_id'],
            [AttemptStore::STATE_REVERSING],
            AttemptStore::STATE_REVERSING,
            [],
            $this->ownerToken,
            self::STALE_CLAIM_SECONDS
        )) {
            return $this->reload($attempt);
        }

        return $this->sendReversal($this->reload($attempt), (string)$details['status'], $details, $inShopperSession);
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
        $outcome = $this->getReversalOutcome($attempt);

        if ($outcome === GatewayPayments::OUTCOME_PAID) {
            $this->store->transition(
                (int)$attempt['attempt_id'],
                [AttemptStore::STATE_REVERSAL_PENDING],
                AttemptStore::STATE_UNRECONCILED,
                [],
                $this->ownerToken
            );
            $this->logger->critical(
                'Checkout.com: the void or refund of a failed order\'s payment was declined. Reconcile it manually.',
                $this->getContext($attempt) + ['action_id' => $attempt['reversal_action_id'] ?? null]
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
     * Re-check an unreconciled attempt: its reversal may have gone through after all (e.g. a void whose response
     * was lost), or an operator may have given the payment back in the dashboard
     *
     * @param array $attempt
     * @param bool $inShopperSession
     * @return array
     */
    private function recheckUnreconciled(array $attempt, bool $inShopperSession): array
    {
        $details = $this->gatewayPayments->getDetails((string)$attempt['payment_id'], (int)$attempt['store_id']);
        $actionId = (string)($attempt['reversal_action_id'] ?? '');
        $givenBack = ($details !== null && GatewayPayments::isGivenBack($details))
            || ($actionId !== ''
                && $this->gatewayPayments->getActionOutcome(
                    (string)$attempt['payment_id'],
                    $actionId,
                    (int)$attempt['store_id']
                ) === GatewayPayments::OUTCOME_UNPAID);

        if (!$givenBack) {
            return $attempt;
        }

        return $this->cleanUp(
            $attempt,
            [AttemptStore::STATE_UNRECONCILED],
            AttemptStore::STATE_REVERSED,
            $inShopperSession
        );
    }

    /**
     * Get the outcome of the attempt's reversal: from its action, else from the payment's status
     *
     * @param array $attempt
     * @return string|null
     */
    private function getReversalOutcome(array $attempt): ?string
    {
        $paymentId = (string)$attempt['payment_id'];
        $actionId = (string)($attempt['reversal_action_id'] ?? '');
        $outcome = $actionId !== ''
            ? $this->gatewayPayments->getActionOutcome($paymentId, $actionId, (int)$attempt['store_id'])
            : GatewayPayments::OUTCOME_PENDING;

        if ($outcome === null || $outcome === GatewayPayments::OUTCOME_PENDING) {
            // The action list may lag behind the payment status
            $details = $this->gatewayPayments->getDetails($paymentId, (int)$attempt['store_id']);

            if ($details !== null && GatewayPayments::isGivenBack($details)) {
                return GatewayPayments::OUTCOME_UNPAID;
            }
        }

        return $outcome;
    }

    /**
     * Release an attempt whose payment is confirmed not taken, after cleaning up its order
     *
     * @param array $attempt
     * @param bool $inShopperSession
     * @return array
     */
    private function fail(array $attempt, bool $inShopperSession): array
    {
        if (!empty($attempt['order_id'])) {
            return $this->cleanUp($attempt, [$attempt['state']], AttemptStore::STATE_FAILED, $inShopperSession);
        }

        $this->store->transition(
            (int)$attempt['attempt_id'],
            [$attempt['state']],
            AttemptStore::STATE_FAILED,
            [],
            $this->ownerToken
        );

        return $this->reload($attempt);
    }

    /**
     * Claim the cleanup, clean up the attempt's order, then its cart, then release it
     *
     * Only the request that wins the claim cleans up, and only it gets the restore result. When the cleanup fails
     * the attempt keeps its hold as cleanup_failed (re-tried later).
     *
     * @param array $attempt
     * @param string[] $fromStates
     * @param string $toState
     * @param bool $inShopperSession
     * @param int $minIdleSeconds claim only a step that went stale
     * @return array
     */
    private function cleanUp(
        array $attempt,
        array $fromStates,
        string $toState,
        bool $inShopperSession,
        int $minIdleSeconds = 0
    ): array {
        $attemptId = (int)$attempt['attempt_id'];

        if (!$this->store->transition(
            $attemptId,
            $fromStates,
            AttemptStore::STATE_CLEANING,
            [],
            $this->ownerToken,
            $minIdleSeconds
        )) {
            return $this->reload($attempt);
        }

        try {
            $restoreResult = $this->cleaner->cleanup(
                (int)$attempt['quote_id'],
                $this->loadOrder($attempt),
                $inShopperSession
            );
        } catch (Throwable $e) {
            $this->store->transition(
                $attemptId,
                [AttemptStore::STATE_CLEANING],
                AttemptStore::STATE_CLEANUP_FAILED,
                [],
                $this->ownerToken
            );
            $this->logger->critical(
                'Checkout.com: the order of a payment that was not taken (or was given back) could not be'
                . ' cancelled; the order and cart are kept on hold and the cleanup is retried.',
                $this->getContext($attempt) + ['error' => $e->getMessage()]
            );

            return $this->reload($attempt);
        }

        $this->store->transition($attemptId, [AttemptStore::STATE_CLEANING], $toState, [], $this->ownerToken);

        return [self::RESTORE_RESULT => $restoreResult] + $this->reload($attempt);
    }

    /**
     * Get the state a cleanup of the attempt ends in
     *
     * @param array $attempt
     * @return string
     */
    private function getCleanupTarget(array $attempt): string
    {
        return empty($attempt['reversal_action_id']) ? AttemptStore::STATE_FAILED : AttemptStore::STATE_REVERSED;
    }

    /**
     * Whether the request this reconciler acts for owns the attempt
     *
     * @param array $attempt
     * @return bool
     */
    private function ownsAttempt(array $attempt): bool
    {
        return $this->ownerToken !== null && ($attempt['owner_token'] ?? null) === $this->ownerToken;
    }

    /**
     * Run a callable on behalf of an owner token, restoring the previous one afterwards
     *
     * @param string|null $ownerToken
     * @param callable $callable
     * @return array
     */
    private function asOwner(?string $ownerToken, callable $callable): array
    {
        $previous = $this->ownerToken;
        $this->ownerToken = $ownerToken;

        try {
            return $callable();
        } finally {
            $this->ownerToken = $previous;
        }
    }

    /**
     * Run a callable in the attempt's store; an error leaves the attempt as it is in the table
     *
     * @param array $attempt
     * @param callable $callable
     * @return array
     */
    private function inStore(array $attempt, callable $callable): array
    {
        try {
            return $this->storeScope->run((int)($attempt['store_id'] ?? 0), $callable);
        } catch (Throwable $e) {
            $this->logger->error('Checkout.com: payment attempt could not be reconciled', [
                'attempt_id' => $attempt['attempt_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return $this->reload($attempt);
        }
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
            // Covers NoSuchEntityException: e.g. the gateway already deleted it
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
            'store_id' => isset($attempt['store_id']) ? (int)$attempt['store_id'] : null,
            'order_increment' => $attempt['increment_id'] ?? null,
        ];
    }
}
