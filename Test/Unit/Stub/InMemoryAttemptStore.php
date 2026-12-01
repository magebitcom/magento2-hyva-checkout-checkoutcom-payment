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
 * Attempt store kept in memory, with the same hold and compare-and-set rules as the table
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
     * Skip the parent constructor
     */
    public function __construct() // phpcs:ignore
    {
    }

    /**
     * @inheritDoc
     */
    public function start(
        int $quoteId,
        int $storeId,
        string $reference,
        string $method,
        ?string $source,
        ?int $orderId = null,
        ?string $incrementId = null
    ): array {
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
            'reference' => $reference,
            'idempotency_key' => 'key-' . $id,
            'payment_id' => null,
            'method' => $method,
            'source' => $source,
            'order_id' => $orderId,
            'increment_id' => $incrementId,
            'state' => self::STATE_REQUESTED,
            'reversal_action_id' => null,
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
        ];
        $this->rows[$id]['active_quote_id'] = self::isHolding($this->rows[$id])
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
            ? $this->rows[$attemptId] + ['age_seconds' => $this->ageSeconds]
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
            if ($row['payment_id'] === $paymentId && $row['active_quote_id'] !== null) {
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
    public function transition(int $attemptId, array $fromStates, string $toState, array $data = []): bool
    {
        if (!isset($this->rows[$attemptId]) || !in_array($this->rows[$attemptId]['state'], $fromStates, true)) {
            return false;
        }

        $row = array_merge(
            $this->rows[$attemptId],
            array_intersect_key($data, array_flip(['payment_id', 'order_id', 'increment_id', 'reversal_action_id']))
        );
        $row['state'] = $toState;

        if (!in_array($toState, self::HOLDING_STATES, true)) {
            $row['active_quote_id'] = null;
        }

        $this->rows[$attemptId] = $row;

        return true;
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
