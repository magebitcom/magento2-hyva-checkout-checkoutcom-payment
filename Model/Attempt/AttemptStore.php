<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Attempt;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;

/**
 * Durable record of every Checkout.com payment attempt, and the retry hold it puts on its quote
 *
 * One row per attempt, keyed by quote id, with the gateway payment id, reference, order and state. While an
 * attempt is in a holding state its quote id is also stored in the unique `active_quote_id` column: a second
 * attempt for the same quote cannot be started (whatever session it comes from) until the first is released.
 * Every state change is a compare-and-set on the current state, so the shopper's request, the status page and
 * the webhook path can race without applying a change twice.
 */
class AttemptStore
{
    /**
     * Table of the attempts
     */
    public const TABLE = 'magebit_checkoutcom_payment_attempt';

    /**
     * Connection the table lives on (the quote tables' connection)
     */
    private const RESOURCE = 'checkout';

    /**
     * The payment request is being sent, or its response was lost: the outcome is unknown
     */
    public const STATE_REQUESTED = 'requested';

    /**
     * The gateway accepted the payment; the order is not saved yet
     */
    public const STATE_ACCEPTED = 'accepted';

    /**
     * The order was saved; the payment is still pending (MB WAY, 3-D Secure)
     */
    public const STATE_PLACED = 'placed';

    /**
     * The order was saved and the payment is authorised or captured
     */
    public const STATE_COMPLETED = 'completed';

    /**
     * The payment was refused or is confirmed not to be taken
     */
    public const STATE_FAILED = 'failed';

    /**
     * A void or refund was accepted by the gateway (HTTP 202) and is not confirmed yet
     */
    public const STATE_REVERSAL_PENDING = 'reversal_pending';

    /**
     * The confirmed reversal is being followed by the order and cart cleanup
     */
    public const STATE_CLEANING = 'cleaning';

    /**
     * The void or refund is confirmed and the attempt's order was cleaned up
     */
    public const STATE_REVERSED = 'reversed';

    /**
     * Money may be held without an order: the reversal failed or was declined; needs a manual reconciliation
     */
    public const STATE_UNRECONCILED = 'unreconciled';

    /**
     * The payment is given back but the attempt's order could not be cancelled or deleted
     */
    public const STATE_CLEANUP_FAILED = 'cleanup_failed';

    /**
     * States in which the attempt keeps its quote on hold
     */
    public const HOLDING_STATES = [
        self::STATE_REQUESTED,
        self::STATE_ACCEPTED,
        self::STATE_PLACED,
        self::STATE_REVERSAL_PENDING,
        self::STATE_CLEANING,
        self::STATE_UNRECONCILED,
        self::STATE_CLEANUP_FAILED,
    ];

    /**
     * Columns a state change may also write
     */
    private const UPDATABLE_COLUMNS = ['payment_id', 'order_id', 'increment_id', 'reversal_action_id'];

    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Start an attempt and put its quote on hold
     *
     * @param int $quoteId
     * @param int $storeId
     * @param string $reference payment reference (order number)
     * @param string $method payment method code
     * @param string|null $source APM source, e.g. mbway
     * @param int|null $orderId order created before the payment (order-first mode)
     * @param string|null $incrementId its order number
     * @return array the attempt
     * @throws AttemptInProgressException when another attempt holds the quote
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
        $connection = $this->resourceConnection->getConnection(self::RESOURCE);
        $row = [
            'quote_id' => $quoteId,
            'active_quote_id' => $quoteId,
            'store_id' => $storeId,
            'reference' => $reference,
            'idempotency_key' => $this->createIdempotencyKey($quoteId, $reference),
            'method' => $method,
            'source' => $source,
            'order_id' => $orderId,
            'increment_id' => $incrementId,
            'state' => self::STATE_REQUESTED,
        ];

        try {
            $connection->insert($this->getTable(), $row);
        } catch (DuplicateException $e) {
            throw new AttemptInProgressException(__('Another payment for this cart is in progress.'), $e);
        }

        return $this->get((int)$connection->lastInsertId($this->getTable()))
            ?? throw new AttemptInProgressException(__('The payment attempt could not be recorded.'));
    }

    /**
     * Get an attempt
     *
     * @param int $attemptId
     * @return array|null
     */
    public function get(int $attemptId): ?array
    {
        return $this->fetchOne('attempt_id = ?', $attemptId);
    }

    /**
     * Get the attempt holding a quote
     *
     * @param int $quoteId
     * @return array|null
     */
    public function getOpenForQuote(int $quoteId): ?array
    {
        return $this->fetchOne('active_quote_id = ?', $quoteId);
    }

    /**
     * Get the holding attempt of a gateway payment
     *
     * @param string $paymentId
     * @return array|null
     */
    public function getOpenByPaymentId(string $paymentId): ?array
    {
        if ($paymentId === '') {
            return null;
        }

        return $this->fetch(
            $this->select()
                ->where('payment_id = ?', $paymentId)
                ->where('active_quote_id IS NOT NULL')
                ->order('attempt_id DESC')
        );
    }

    /**
     * Get the attempt of a gateway payment, in any state
     *
     * @param string $paymentId
     * @return array|null
     */
    public function findByPaymentId(string $paymentId): ?array
    {
        if ($paymentId === '') {
            return null;
        }

        return $this->fetch($this->select()->where('payment_id = ?', $paymentId)->order('attempt_id DESC'));
    }

    /**
     * Change the state of an attempt if it is still in one of the expected states
     *
     * Releases the quote when the new state is not a holding state.
     *
     * @param int $attemptId
     * @param string[] $fromStates
     * @param string $toState
     * @param array $data values of payment_id, order_id, increment_id or reversal_action_id to write as well
     * @return bool whether the attempt was in an expected state and was changed
     */
    public function transition(int $attemptId, array $fromStates, string $toState, array $data = []): bool
    {
        $values = array_intersect_key($data, array_flip(self::UPDATABLE_COLUMNS));
        $values['state'] = $toState;

        if (!in_array($toState, self::HOLDING_STATES, true)) {
            $values['active_quote_id'] = null;
        }

        $connection = $this->resourceConnection->getConnection(self::RESOURCE);

        return $connection->update(
            $this->getTable(),
            $values,
            [
                'attempt_id = ?' => $attemptId,
                'state IN (?)' => $fromStates,
            ]
        ) > 0;
    }

    /**
     * Whether an attempt keeps its quote on hold
     *
     * @param array $attempt
     * @return bool
     */
    public static function isHolding(array $attempt): bool
    {
        return in_array($attempt['state'] ?? '', self::HOLDING_STATES, true);
    }

    /**
     * Create the idempotency key of an attempt's requests
     *
     * Unique per attempt; the requests of one attempt (payment, void, refund) derive their keys from it.
     *
     * @param int $quoteId
     * @param string $reference
     * @return string
     */
    private function createIdempotencyKey(int $quoteId, string $reference): string
    {
        return sprintf('mbcko-%d-%s-%s', $quoteId, substr(hash('sha256', $reference), 0, 8), bin2hex(random_bytes(8)));
    }

    /**
     * Fetch one attempt
     *
     * @param string $condition
     * @param int $value
     * @return array|null
     */
    private function fetchOne(string $condition, int $value): ?array
    {
        return $this->fetch($this->select()->where($condition, $value));
    }

    /**
     * Select attempts with their age in seconds, computed by the database so the clock and time zone are its own
     *
     * @return Select
     */
    private function select(): Select
    {
        return $this->resourceConnection->getConnection(self::RESOURCE)->select()->from(
            $this->getTable(),
            ['*', 'age_seconds' => new Expression('TIMESTAMPDIFF(SECOND, created_at, CURRENT_TIMESTAMP)')]
        );
    }

    /**
     * Fetch the first attempt of a select
     *
     * @param Select $select
     * @return array|null
     */
    private function fetch(Select $select): ?array
    {
        $row = $this->resourceConnection->getConnection(self::RESOURCE)->fetchRow($select->limit(1));

        return is_array($row) ? $row : null;
    }

    /**
     * Get the table name
     *
     * @return string
     */
    private function getTable(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE, self::RESOURCE);
    }
}
