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
 * Durable record of every Checkout.com payment attempt, the claim it puts on its quote, and who may act on it
 *
 * One row per attempt, with the gateway payment id, reference, amount, order and state.
 *
 * - Claim: while an attempt is in a holding state, and for good once it produced the quote's paid order
 *   (completed), its quote id is stored in the unique `active_quote_id` column. A second attempt for the same quote
 *   fails at insert, whatever session it comes from; a quote that produced an order can never be paid again.
 * - Owner lease: the place-order request that started the attempt owns it (`owner_token`) until
 *   `lease_expires_at`. Every state change is a compare-and-set on the current state that is refused while another
 *   request holds a live lease, so the webhook path, the status page and the cron can never act on an attempt whose
 *   placement is still running.
 * - `version` changes on every update, so a compare-and-set reports its row even when no other value changes.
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
     * How long the placing request owns its attempt; renewed before the order is created and saved
     */
    public const LEASE_SECONDS = 300;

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
     * The order was saved and the payment is authorised or captured; keeps its claim on the quote for good
     */
    public const STATE_COMPLETED = 'completed';

    /**
     * The payment was refused or is confirmed not to be taken
     */
    public const STATE_FAILED = 'failed';

    /**
     * A void or refund was claimed by one request and is being sent to the gateway
     */
    public const STATE_REVERSING = 'reversing';

    /**
     * A void or refund was accepted by the gateway (HTTP 202) and is not confirmed yet
     */
    public const STATE_REVERSAL_PENDING = 'reversal_pending';

    /**
     * The confirmed outcome is being followed by the order and cart cleanup
     */
    public const STATE_CLEANING = 'cleaning';

    /**
     * The void or refund is confirmed and the attempt's order was cleaned up
     */
    public const STATE_REVERSED = 'reversed';

    /**
     * Money may be held without an order: the reversal failed or was declined; re-checked, may need an operator
     */
    public const STATE_UNRECONCILED = 'unreconciled';

    /**
     * The payment is given back or not taken, but the attempt's order could not be cancelled or deleted
     */
    public const STATE_CLEANUP_FAILED = 'cleanup_failed';

    /**
     * No payment, or no payment proven to be this attempt's, could be found, or an order exists that a reversal
     * could hit: never released automatically, re-checked, and otherwise left to an operator
     */
    public const STATE_NEEDS_RECONCILIATION = 'needs_reconciliation';

    /**
     * States in which the attempt keeps its quote on hold
     */
    public const HOLDING_STATES = [
        self::STATE_REQUESTED,
        self::STATE_ACCEPTED,
        self::STATE_PLACED,
        self::STATE_REVERSING,
        self::STATE_REVERSAL_PENDING,
        self::STATE_CLEANING,
        self::STATE_UNRECONCILED,
        self::STATE_CLEANUP_FAILED,
        self::STATE_NEEDS_RECONCILIATION,
    ];

    /**
     * Columns a state change may also write
     */
    private const UPDATABLE_COLUMNS = [
        'payment_id',
        'order_id',
        'increment_id',
        'reversal_action_id',
        'reference',
        'amount_minor',
        'currency',
    ];

    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Start an attempt, claim its quote and make the calling request its owner
     *
     * Called before an order number is reserved or an order is created: the reference, order and amount are added
     * with bind() once they exist.
     *
     * @param int $quoteId
     * @param int $storeId
     * @param string $method payment method code
     * @param string|null $source APM source, e.g. mbway
     * @param string $ownerToken token of the calling request
     * @return array the attempt
     * @throws AttemptInProgressException when another attempt holds or has completed the quote
     */
    public function start(int $quoteId, int $storeId, string $method, ?string $source, string $ownerToken): array
    {
        $connection = $this->resourceConnection->getConnection(self::RESOURCE);
        $row = [
            'quote_id' => $quoteId,
            'active_quote_id' => $quoteId,
            'store_id' => $storeId,
            'reference' => '',
            'idempotency_key' => self::createAttemptKey($quoteId),
            'method' => $method,
            'source' => $source,
            'state' => self::STATE_REQUESTED,
            'owner_token' => $ownerToken,
            'lease_expires_at' => $this->leaseExpiry(),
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
        return $this->fetch($this->select()->where('attempt_id = ?', $attemptId));
    }

    /**
     * Get the attempt holding a quote, or the completed attempt that produced its order
     *
     * @param int $quoteId
     * @return array|null
     */
    public function getOpenForQuote(int $quoteId): ?array
    {
        return $this->fetch($this->select()->where('active_quote_id = ?', $quoteId));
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
                ->where('state IN (?)', self::HOLDING_STATES)
                ->order('attempt_id DESC')
        );
    }

    /**
     * Get the holding attempt with an attempt key (the `magebit_attempt` payment metadata)
     *
     * @param string $attemptKey
     * @return array|null
     */
    public function getOpenByAttemptKey(string $attemptKey): ?array
    {
        if ($attemptKey === '') {
            return null;
        }

        return $this->fetch(
            $this->select()
                ->where('idempotency_key = ?', $attemptKey)
                ->where('state IN (?)', self::HOLDING_STATES)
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
     * Change the state of an attempt if it is still in one of the expected states and nobody else owns it
     *
     * Refused while another request holds a live lease on the attempt. Releases the quote when the new state is
     * neither a holding state nor completed.
     *
     * @param int $attemptId
     * @param string[] $fromStates
     * @param string $toState
     * @param array $data values of the UPDATABLE_COLUMNS to write as well
     * @param string|null $ownerToken token of the calling request, when it owns the attempt
     * @param int $minIdleSeconds only when the attempt was not changed for at least this long (stale claims)
     * @return bool whether the change was applied
     */
    public function transition(
        int $attemptId,
        array $fromStates,
        string $toState,
        array $data = [],
        ?string $ownerToken = null,
        int $minIdleSeconds = 0
    ): bool {
        $values = array_intersect_key($data, array_flip(self::UPDATABLE_COLUMNS));
        $values['state'] = $toState;
        $values['version'] = new Expression('version + 1');
        $values['next_check_at'] = null;

        if (!in_array($toState, self::HOLDING_STATES, true) && $toState !== self::STATE_COMPLETED) {
            $values['active_quote_id'] = null;
        }

        $where = [
            'attempt_id = ?' => $attemptId,
            'state IN (?)' => $fromStates,
        ];
        $where[] = $this->notLeasedByOtherCondition($ownerToken);

        if ($minIdleSeconds > 0) {
            $where['updated_at <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? SECOND)'] = $minIdleSeconds;
        }

        return $this->resourceConnection->getConnection(self::RESOURCE)->update($this->getTable(), $values, $where) > 0;
    }

    /**
     * Extend the owner's lease, while it still owns the attempt in one of the given states
     *
     * @param int $attemptId
     * @param string $ownerToken
     * @param string[] $states
     * @return bool false when the lease was lost (expired and taken over) or the state changed
     */
    public function renewLease(int $attemptId, string $ownerToken, array $states): bool
    {
        return $this->resourceConnection->getConnection(self::RESOURCE)->update(
            $this->getTable(),
            ['lease_expires_at' => $this->leaseExpiry(), 'version' => new Expression('version + 1')],
            [
                'attempt_id = ?' => $attemptId,
                'owner_token = ?' => $ownerToken,
                'state IN (?)' => $states,
            ]
        ) > 0;
    }

    /**
     * End the owner's lease: from now on the reconciler may act on the attempt
     *
     * @param int $attemptId
     * @param string $ownerToken
     * @return void
     */
    public function releaseLease(int $attemptId, string $ownerToken): void
    {
        $this->resourceConnection->getConnection(self::RESOURCE)->update(
            $this->getTable(),
            ['owner_token' => null, 'lease_expires_at' => null, 'version' => new Expression('version + 1')],
            ['attempt_id = ?' => $attemptId, 'owner_token = ?' => $ownerToken]
        );
    }

    /**
     * Put off the next background check of an attempt that is still holding
     *
     * @param int $attemptId
     * @param int $delaySeconds
     * @return void
     */
    public function scheduleRecheck(int $attemptId, int $delaySeconds): void
    {
        $this->resourceConnection->getConnection(self::RESOURCE)->update(
            $this->getTable(),
            [
                'check_count' => new Expression('check_count + 1'),
                'next_check_at' => new Expression(
                    sprintf('DATE_ADD(CURRENT_TIMESTAMP, INTERVAL %d SECOND)', max(0, $delaySeconds))
                ),
                'version' => new Expression('version + 1'),
            ],
            ['attempt_id = ?' => $attemptId]
        );
    }

    /**
     * Get holding attempts that no request owns, unchanged for a while and due for a background check
     *
     * @param int $minIdleSeconds
     * @param int $limit
     * @return array[]
     */
    public function getDueForReconciliation(int $minIdleSeconds, int $limit): array
    {
        $select = $this->select()
            ->where('state IN (?)', self::HOLDING_STATES)
            ->where($this->notLeasedByOtherCondition(null))
            ->where('next_check_at IS NULL OR next_check_at <= CURRENT_TIMESTAMP')
            ->where('updated_at <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? SECOND)', $minIdleSeconds)
            ->order('attempt_id ASC')
            ->limit($limit);

        return $this->resourceConnection->getConnection(self::RESOURCE)->fetchAll($select);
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
     * Whether another request than the given owner holds a live lease on the attempt
     *
     * @param array $attempt as returned by this store (with `lease_active`)
     * @param string|null $ownerToken
     * @return bool
     */
    public static function isLeasedByOther(array $attempt, ?string $ownerToken): bool
    {
        return !empty($attempt['lease_active'])
            && ($ownerToken === null || ($attempt['owner_token'] ?? null) !== $ownerToken);
    }

    /**
     * Create the unique key of an attempt
     *
     * Sent as `magebit_attempt` in the payment's metadata, and the base of the idempotency keys of the attempt's
     * requests (payment, void, refund).
     *
     * @param int $quoteId
     * @return string
     */
    public static function createAttemptKey(int $quoteId): string
    {
        return sprintf('mbcko-%d-%s', $quoteId, bin2hex(random_bytes(12)));
    }

    /**
     * SQL condition: no other request than the given owner holds a live lease
     *
     * @param string|null $ownerToken
     * @return string
     */
    private function notLeasedByOtherCondition(?string $ownerToken): string
    {
        $connection = $this->resourceConnection->getConnection(self::RESOURCE);
        $condition = 'owner_token IS NULL OR lease_expires_at IS NULL OR lease_expires_at <= CURRENT_TIMESTAMP';

        if ($ownerToken !== null && $ownerToken !== '') {
            $condition .= $connection->quoteInto(' OR owner_token = ?', $ownerToken);
        }

        return '(' . $condition . ')';
    }

    /**
     * Expression of a new lease's expiry, on the database's clock
     *
     * @return Expression
     */
    private function leaseExpiry(): Expression
    {
        return new Expression(sprintf('DATE_ADD(CURRENT_TIMESTAMP, INTERVAL %d SECOND)', self::LEASE_SECONDS));
    }

    /**
     * Select attempts with their age, idle time, start time and lease, computed on the database's clock
     *
     * @return Select
     */
    private function select(): Select
    {
        return $this->resourceConnection->getConnection(self::RESOURCE)->select()->from(
            $this->getTable(),
            [
                '*',
                'age_seconds' => new Expression('TIMESTAMPDIFF(SECOND, created_at, CURRENT_TIMESTAMP)'),
                'idle_seconds' => new Expression('TIMESTAMPDIFF(SECOND, updated_at, CURRENT_TIMESTAMP)'),
                'started_at_ts' => new Expression('UNIX_TIMESTAMP(created_at)'),
                'lease_active' => new Expression(
                    'IF(owner_token IS NOT NULL AND lease_expires_at > CURRENT_TIMESTAMP, 1, 0)'
                ),
            ]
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
