<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Attempt;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order;

/**
 * Reads from the database which live orders could be hit by reversing an attempt's payment
 *
 * Read straight from the sales tables (no repository cache), so a reconciler sees an order another request saved
 * a moment ago.
 */
class AttemptOrders
{
    /**
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Get the live (not cancelled) orders of a quote or with one of the given order numbers
     *
     * @param int $quoteId
     * @param string[] $incrementIds e.g. the attempt's reference and the payment's reference
     * @return array[] rows: entity_id, increment_id, quote_id, state, payment_ids (gateway payment ids on the order)
     */
    public function findLiveOrders(int $quoteId, array $incrementIds): array
    {
        $connection = $this->resourceConnection->getConnection('sales');
        $incrementIds = array_values(array_unique(array_filter(array_map('strval', $incrementIds))));
        $condition = $connection->quoteInto('o.quote_id = ?', $quoteId);

        if ($incrementIds !== []) {
            $condition .= $connection->quoteInto(' OR o.increment_id IN (?)', $incrementIds);
        }

        $select = $connection->select()
            ->from(
                ['o' => $this->resourceConnection->getTableName('sales_order', 'sales')],
                ['entity_id', 'increment_id', 'quote_id', 'state']
            )
            ->joinLeft(
                ['p' => $this->resourceConnection->getTableName('sales_order_payment', 'sales')],
                'p.parent_id = o.entity_id',
                ['last_trans_id', 'additional_information']
            )
            ->where('(' . $condition . ')')
            ->where('o.state <> ?', Order::STATE_CANCELED);

        $orders = [];

        foreach ($connection->fetchAll($select) as $row) {
            $orders[] = [
                'entity_id' => (int)$row['entity_id'],
                'increment_id' => (string)$row['increment_id'],
                'quote_id' => (int)$row['quote_id'],
                'state' => (string)$row['state'],
                'payment_ids' => $this->getPaymentIds($row),
            ];
        }

        return $orders;
    }

    /**
     * Get the gateway payment ids an order payment row records
     *
     * @param array $row
     * @return string[]
     */
    private function getPaymentIds(array $row): array
    {
        $ids = [];
        $info = json_decode((string)($row['additional_information'] ?? ''), true);

        if (is_array($info) && is_string($info['transaction_info']['id'] ?? null)) {
            $ids[] = $info['transaction_info']['id'];
        }

        if (!empty($row['last_trans_id'])) {
            // The gateway's transactions are named after the payment id (or its action ids)
            $ids[] = (string)$row['last_trans_id'];
        }

        return array_values(array_unique($ids));
    }
}
