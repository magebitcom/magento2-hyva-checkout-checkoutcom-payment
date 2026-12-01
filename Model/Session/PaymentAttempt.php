<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Session;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Server-side record of the checkout session's latest Checkout.com payment attempt
 *
 * Written as soon as the gateway accepts a payment, so that a payment taken for an order that then fails can
 * be reversed or reconciled, and so that the MB WAY status page can still conclude when the order is gone.
 * It is stored in the checkout session only and never sent to the browser.
 */
class PaymentAttempt
{
    /**
     * Checkout session key of the record
     */
    public const SESSION_KEY = 'checkoutcom_payment_attempt';

    /**
     * The gateway accepted the payment; the order is not saved yet
     */
    public const STATE_ACCEPTED = 'accepted';

    /**
     * The order was saved with the accepted payment
     */
    public const STATE_PLACED = 'placed';

    /**
     * The order failed after acceptance and the payment was voided or refunded
     */
    public const STATE_REVERSED = 'reversed';

    /**
     * The order failed after acceptance and the payment could not be voided or refunded
     */
    public const STATE_UNRECONCILED = 'unreconciled';

    /**
     * @param CheckoutSession $checkoutSession
     * @param DateTime $dateTime
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly DateTime $dateTime,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Record a payment the gateway accepted
     *
     * @param Quote $quote
     * @param string $reference payment reference sent to the gateway (the order number)
     * @param string $paymentId gateway payment id
     * @param string $method payment method code
     * @param string|null $source APM source, e.g. mbway
     * @return void
     */
    public function recordAccepted(
        Quote $quote,
        string $reference,
        string $paymentId,
        string $method,
        ?string $source = null
    ): void {
        $this->write([
            'state' => self::STATE_ACCEPTED,
            'quote_id' => (int)$quote->getId(),
            'store_id' => (int)$quote->getStoreId(),
            'reference' => $reference,
            'payment_id' => $paymentId,
            'method' => $method,
            'source' => $source,
            'order_id' => null,
            'increment_id' => null,
            'started_at' => $this->now(),
        ]);
    }

    /**
     * Record the order saved with the accepted payment
     *
     * @param OrderInterface $order
     * @return void
     */
    public function recordPlaced(OrderInterface $order): void
    {
        $attempt = $this->get();

        if ($attempt === null) {
            return;
        }

        $attempt['state'] = self::STATE_PLACED;
        $attempt['order_id'] = (int)$order->getEntityId();
        $attempt['increment_id'] = (string)$order->getIncrementId();
        $attempt['quote_id'] = (int)$order->getQuoteId() ?: $attempt['quote_id'];
        $this->write($attempt);
    }

    /**
     * Change the state of the current record
     *
     * @param string $state
     * @return void
     */
    public function setState(string $state): void
    {
        $attempt = $this->get();

        if ($attempt !== null) {
            $attempt['state'] = $state;
            $this->write($attempt);
        }
    }

    /**
     * Get the current record
     *
     * @return array|null
     */
    public function get(): ?array
    {
        $attempt = $this->checkoutSession->getData(self::SESSION_KEY);

        return is_array($attempt) && isset($attempt['state'], $attempt['quote_id']) ? $attempt : null;
    }

    /**
     * Get the record of the session's last order when it is an MB WAY order placed in the current store
     *
     * Still available after that order was deleted (e.g. by the gateway's failed-payment handling), so the
     * status page can conclude.
     *
     * @return array|null
     */
    public function getMbWayAttempt(): ?array
    {
        $attempt = $this->get();

        if ($attempt === null
            || $attempt['state'] !== self::STATE_PLACED
            || ($attempt['source'] ?? null) !== 'mbway'
            || empty($attempt['order_id'])
            || (int)$attempt['order_id'] !== (int)$this->checkoutSession->getLastOrderId()
            || (int)$attempt['store_id'] !== (int)$this->storeManager->getStore()->getId()
        ) {
            return null;
        }

        return $attempt;
    }

    /**
     * Get the current time as a UNIX timestamp
     *
     * @return int
     */
    public function now(): int
    {
        return (int)$this->dateTime->gmtTimestamp();
    }

    /**
     * Whether a payment taken for this quote could not be reversed after its order failed
     *
     * @param int $quoteId
     * @return bool
     */
    public function hasUnreconciledPayment(int $quoteId): bool
    {
        $attempt = $this->get();

        return $attempt !== null
            && $attempt['state'] === self::STATE_UNRECONCILED
            && (int)$attempt['quote_id'] === $quoteId;
    }

    /**
     * Remove the record
     *
     * @return void
     */
    public function clear(): void
    {
        /** @noinspection PhpUndefinedMethodInspection */
        $this->checkoutSession->unsetData(self::SESSION_KEY);
    }

    /**
     * Store the record
     *
     * @param array $attempt
     * @return void
     */
    private function write(array $attempt): void
    {
        $this->checkoutSession->setData(self::SESSION_KEY, $attempt);
    }
}
