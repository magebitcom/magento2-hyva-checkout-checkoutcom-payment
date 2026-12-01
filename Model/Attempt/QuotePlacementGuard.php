<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Attempt;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\CartLockedException;
use Magento\Quote\Model\CartMutexInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;

/**
 * Serialises the placement of a quote and refuses a stale or already ordered quote
 *
 * The gateway creates orders with QuoteManagement::submit(), which (unlike QuoteManagement::placeOrder()) takes
 * neither Magento's cart lock nor reloads the active quote. Every Checkout.com placement of this module (Hyvä's
 * place-order call, the wallet components, the express endpoint) therefore runs inside Magento's own cart mutex
 * (CartMutexInterface, lock `cart_lock_<quote id>`, the lock QuoteManagement::placeOrder() takes), before an order
 * number is reserved or an order is created. Inside the lock the quote is read again from the database: it must
 * still be active, with the grand total, currency and reserved order number of the quote this request is about to
 * charge, and no live order may have been placed from it.
 */
class QuotePlacementGuard
{
    /**
     * Order states of a quote's order that make the quote ordered (a cancelled or unpaid order does not)
     */
    private const OPEN_ORDER_STATES = [Order::STATE_CANCELED, Order::STATE_NEW, Order::STATE_PENDING_PAYMENT];

    /**
     * @param CartMutexInterface $cartMutex
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        private readonly CartMutexInterface $cartMutex,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Run a placement under the quote's cart lock, after checking the quote is still the one to charge
     *
     * @param Quote $quote
     * @param callable $placement
     * @return mixed the placement's result
     * @throws LocalizedException when the quote is locked by another request, changed or already ordered
     */
    public function run(Quote $quote, callable $placement): mixed
    {
        try {
            return $this->cartMutex->execute((int)$quote->getId(), function () use ($quote, $placement) {
                $this->assertPlaceable($quote);

                return $placement();
            });
        } catch (CartLockedException) {
            throw new LocalizedException(__(
                'Your order is already being placed. Please wait a moment and do not pay again.'
            ));
        }
    }

    /**
     * Check, from the database, that the quote is still the active quote this request is about to charge
     *
     * @param Quote $quote
     * @return void
     * @throws LocalizedException
     */
    public function assertPlaceable(Quote $quote): void
    {
        $connection = $this->resourceConnection->getConnection('checkout');
        $row = $connection->fetchRow(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('quote', 'checkout'),
                    ['is_active', 'grand_total', 'quote_currency_code', 'reserved_order_id']
                )
                ->where('entity_id = ?', (int)$quote->getId())
        );

        if (!is_array($row) || !(int)$row['is_active']) {
            throw new LocalizedException(__(
                'This cart has already been ordered or is no longer available. Please check your orders before'
                . ' paying again.'
            ));
        }

        $reservedInDb = (string)($row['reserved_order_id'] ?? '');
        $reservedHere = (string)$quote->getReservedOrderId();

        if (abs((float)$row['grand_total'] - (float)$quote->getGrandTotal()) > 0.00001
            || (string)$row['quote_currency_code'] !== (string)$quote->getQuoteCurrencyCode()
            || ($reservedInDb !== '' && $reservedHere !== '' && $reservedInDb !== $reservedHere)
        ) {
            throw new LocalizedException(__(
                'Your cart was updated in the meantime. Please review your order total and try again.'
            ));
        }

        if ($this->hasOrder((int)$quote->getId())) {
            throw new LocalizedException(__(
                'This cart has already been ordered. Please check your orders before paying again.'
            ));
        }
    }

    /**
     * Whether a live order (not cancelled, not merely waiting for its payment) was placed from the quote
     *
     * @param int $quoteId
     * @return bool
     */
    private function hasOrder(int $quoteId): bool
    {
        $connection = $this->resourceConnection->getConnection('sales');

        return (bool)$connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('sales_order', 'sales'), ['entity_id'])
                ->where('quote_id = ?', $quoteId)
                ->where('state NOT IN (?)', self::OPEN_ORDER_STATES)
                ->limit(1)
        );
    }
}
