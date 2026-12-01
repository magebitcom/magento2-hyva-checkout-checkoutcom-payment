<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Stub;

use Magebit\CheckoutComPayment\Model\Attempt\AttemptInProgressException;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;

/**
 * Attempt store kept in memory, with the same claim, lease and compare-and-set rules as the table
 *
 * A lease is live while `lease_active` is true (tests expire it by setting it to false). `transitions` records every
 * applied change, so a test can assert that nothing was changed.
 */
class InMemoryAttemptStore extends AttemptStore
{
    /**
     * @var array[]
     */
    public array $rows = [];

    /**
     * @var int
     */
    public int $ageSeconds = 0;

    /**
     * @var int
     */
    public int $idleSeconds = 0;

    /**
     * @var array[] applied transitions: [attempt id, from, to]
     */
    public array $transitions = [];

    /**
     * Skip the parent constructor
     */
    public function __construct() // phpcs:ignore
    {
    }

    /**
     * @inheritDoc
     */
    public function start(int $quoteId, int $storeId, string $method, ?string $source, string $ownerToken): array
    {
        foreach ($this->rows as $row) {
            if ($row['active_quote_id'] === $quoteId) {
                throw new AttemptInProgressException(__('Another payment for this cart is in progress.'));
            }
        }

        $id = count($this->rows) + 1;
        $this->rows[$id] = [
            'attempt_id' => $id,
            'quote_id' => $quoteId,
            'active_quote_id' => $quoteId,
            'store_id' => $storeId,
            'reference' => '',
            'idempotency_key' => 'key-' . $id,
            'payment_id' => null,
            'method' => $method,
            'source' => $source,
            'order_id' => null,
            'increment_id' => null,
            'state' => self::STATE_REQUESTED,
            'reversal_action_id' => null,
            'amount_minor' => null,
            'currency' => null,
            'owner_token' => $ownerToken,
            'lease_active' => true,
            'check_count' => 0,
            'started_at_ts' => 1700000000,
        ];

        return $this->get($id);
    }

    /**
     * Add a row as it would be in the table
     *
     * @param array $row
     * @return array
     */
    public function add(array $row): array
    {
        $id = count($this->rows) + 1;
        $this->rows[$id] = $row + [
            'attempt_id' => $id,
            'quote_id' => 7,
            'store_id' => 1,
            'reference' => '000000200',
            'idempotency_key' => 'key-' . $id,
            'payment_id' => 'pay_1',
            'method' => 'checkoutcom_apm',
            'source' => 'mbway',
            'order_id' => null,
            'increment_id' => null,
            'state' => self::STATE_PLACED,
            'reversal_action_id' => null,
            'amount_minor' => 1003,
            'currency' => 'EUR',
            'owner_token' => null,
            'lease_active' => false,
            'check_count' => 0,
            'started_at_ts' => 1700000000,
        ];
        $state = $this->rows[$id]['state'];
        $this->rows[$id]['active_quote_id'] = self::isHolding($this->rows[$id]) || $state === self::STATE_COMPLETED
            ? (int)$this->rows[$id]['quote_id']
            : null;

        return $this->get($id);
    }

    /**
     * @inheritDoc
     */
    public function get(int $attemptId): ?array
    {
        return isset($this->rows[$attemptId])
            ? $this->rows[$attemptId] + ['age_seconds' => $this->ageSeconds, 'idle_seconds' => $this->idleSeconds]
            : null;
    }

    /**
     * @inheritDoc
     */
    public function getOpenForQuote(int $quoteId): ?array
    {
        foreach ($this->rows as $id => $row) {
            if ($row['active_quote_id'] === $quoteId) {
                return $this->get($id);
            }
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function getOpenByPaymentId(string $paymentId): ?array
    {
        foreach (array_reverse($this->rows, true) as $id => $row) {
            if ($paymentId !== '' && $row['payment_id'] === $paymentId && self::isHolding($row)) {
                return $this->get($id);
            }
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function getOpenByAttemptKey(string $attemptKey): ?array
    {
        foreach ($this->rows as $id => $row) {
            if ($attemptKey !== '' && $row['idempotency_key'] === $attemptKey && self::isHolding($row)) {
                return $this->get($id);
            }
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function findByPaymentId(string $paymentId): ?array
    {
        foreach (array_reverse($this->rows, true) as $id => $row) {
            if ($row['payment_id'] === $paymentId) {
                return $this->get($id);
            }
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function transition(
        int $attemptId,
        array $fromStates,
        string $toState,
        array $data = [],
        ?string $ownerToken = null,
        int $minIdleSeconds = 0
    ): bool {
        $row = $this->rows[$attemptId] ?? null;

        if ($row === null
            || !in_array($row['state'], $fromStates, true)
            || self::isLeasedByOther($row, $ownerToken)
            || $this->idleSeconds < $minIdleSeconds
        ) {
            return false;
        }

        $from = $row['state'];
        $row = array_merge($row, array_intersect_key($data, array_flip([
            'payment_id', 'order_id', 'increment_id', 'reversal_action_id', 'reference', 'amount_minor', 'currency',
        ])));
        $row['state'] = $toState;

        if (!in_array($toState, self::HOLDING_STATES, true) && $toState !== self::STATE_COMPLETED) {
            $row['active_quote_id'] = null;
        }

        $this->rows[$attemptId] = $row;
        $this->transitions[] = [$attemptId, $from, $toState];

        return true;
    }

    /**
     * @inheritDoc
     */
    public function renewLease(int $attemptId, string $ownerToken, array $states): bool
    {
        $row = $this->rows[$attemptId] ?? null;

        if ($row === null || $row['owner_token'] !== $ownerToken || !in_array($row['state'], $states, true)) {
            return false;
        }

        $this->rows[$attemptId]['lease_active'] = true;

        return true;
    }

    /**
     * @inheritDoc
     */
    public function releaseLease(int $attemptId, string $ownerToken): void
    {
        if (($this->rows[$attemptId]['owner_token'] ?? null) === $ownerToken) {
            $this->rows[$attemptId]['owner_token'] = null;
            $this->rows[$attemptId]['lease_active'] = false;
        }
    }

    /**
     * @inheritDoc
     */
    public function scheduleRecheck(int $attemptId, int $delaySeconds): void
    {
        $this->rows[$attemptId]['check_count']++;
        $this->rows[$attemptId]['next_check_in'] = $delaySeconds;
    }

    /**
     * @inheritDoc
     */
    public function getDueForReconciliation(int $minIdleSeconds, int $limit): array
    {
        $due = [];

        foreach ($this->rows as $id => $row) {
            if (self::isHolding($row) && empty($row['lease_active']) && $this->idleSeconds >= $minIdleSeconds) {
                $due[] = $this->get($id);
            }
        }

        return array_slice($due, 0, $limit);
    }

    /**
     * Get the state of an attempt
     *
     * @param int $attemptId
     * @return string|null
     */
    public function stateOf(int $attemptId = 1): ?string
    {
        return $this->rows[$attemptId]['state'] ?? null;
    }
}
