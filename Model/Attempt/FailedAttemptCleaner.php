<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Attempt;

use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderStatusHandlerService;
use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
use Magento\Sales\Api\Data\OrderInterface;
use Throwable;

/**
 * Cleans up after an attempt whose payment is confirmed not taken: first its order, then its cart
 *
 * The order is handled first (order-first mode: the gateway's failed-payment handling, which cancels or
 * deletes it as configured; payment-first mode: cancelled and deleted as the gateway does for a failed
 * payment-first order). Only when that worked is the cart given back, so a failing cleanup never leaves the
 * shopper with an open cart next to a live order: the exception is passed on and the caller keeps both on hold.
 */
class FailedAttemptCleaner
{
    /**
     * @param Config $config
     * @param OrderHandlerService $orderHandler
     * @param OrderStatusHandlerService $orderStatusHandler
     * @param AttemptQuoteRestorer $quoteRestorer
     */
    public function __construct(
        private readonly Config $config,
        private readonly OrderHandlerService $orderHandler,
        private readonly OrderStatusHandlerService $orderStatusHandler,
        private readonly AttemptQuoteRestorer $quoteRestorer
    ) {
    }

    /**
     * Cancel or delete the attempt's order, then give back its cart
     *
     * @param int $quoteId the attempt's quote
     * @param OrderInterface|null $order the attempt's order, when there is one
     * @param bool $attachToSession make the restored cart the current session's cart
     * @return string the AttemptQuoteRestorer result
     * @throws Throwable when the order could not be cancelled or deleted; the cart is then not given back
     */
    public function cleanup(int $quoteId, ?OrderInterface $order, bool $attachToSession = true): string
    {
        if ($order !== null) {
            if ($this->config->isPaymentWithOrderFirst()) {
                $this->orderStatusHandler->handleFailedPayment($order);
            } else {
                // Payment first: the order only exists because a payment was accepted, and that payment is
                // confirmed given back
                $this->orderHandler->deleteOrder($order);
            }
        }

        return $this->quoteRestorer->restore($quoteId, $order, $attachToSession);
    }
}
