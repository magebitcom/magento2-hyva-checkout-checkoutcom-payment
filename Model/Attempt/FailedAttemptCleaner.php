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
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Throwable;

/**
 * Cleans up after an attempt whose payment is confirmed not taken (or given back): first its order, then its cart
 *
 * The order is handled first (order-first mode: the gateway's failed-payment handling, which cancels or deletes
 * it as configured; payment-first mode: cancelled and deleted as the gateway does for a failed payment-first
 * order). The order is then loaded again: when it still exists and is not cancelled (e.g. "Order action on failed
 * payment" = "Do nothing"), it is cancelled here, because the cart is about to be given back. Only when the order is
 * verified cancelled or deleted is the cart given back, so a failing cleanup never leaves the shopper with an open
 * cart next to a live order: the exception is passed on and the caller keeps both on hold.
 *
 * Safe to run again for the same attempt (a crashed cleanup is retried): a cancelled or deleted order is left as
 * it is, and a cart that is already active is not touched.
 */
class FailedAttemptCleaner
{
    /**
     * @param Config $config
     * @param OrderHandlerService $orderHandler
     * @param OrderStatusHandlerService $orderStatusHandler
     * @param AttemptQuoteRestorer $quoteRestorer
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderManagementInterface $orderManagement
     */
    public function __construct(
        private readonly Config $config,
        private readonly OrderHandlerService $orderHandler,
        private readonly OrderStatusHandlerService $orderStatusHandler,
        private readonly AttemptQuoteRestorer $quoteRestorer,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly OrderManagementInterface $orderManagement
    ) {
    }

    /**
     * Cancel or delete the attempt's order, verify it, then give back its cart
     *
     * @param int $quoteId the attempt's quote
     * @param OrderInterface|null $order the attempt's order, when there is one
     * @param bool $attachToSession make the restored cart the current session's cart
     * @return string the AttemptQuoteRestorer result
     * @throws Throwable when the order could not be cancelled or deleted; the cart is then not given back
     */
    public function cleanup(int $quoteId, ?OrderInterface $order, bool $attachToSession = true): string
    {
        if ($order !== null && $order->getState() !== Order::STATE_CANCELED) {
            if ($this->config->isPaymentWithOrderFirst()) {
                $this->orderStatusHandler->handleFailedPayment($order);
            } else {
                // Payment first: the order only exists because a payment was accepted, and that payment is
                // confirmed given back
                $this->orderHandler->deleteOrder($order);
            }

            $this->assertCancelledOrDeleted((int)$order->getEntityId());
        }

        return $this->quoteRestorer->restore($quoteId, $order, $attachToSession);
    }

    /**
     * Make sure the order is cancelled or deleted, cancelling it if the gateway's handling left it open
     *
     * @param int $orderId
     * @return void
     * @throws LocalizedException when the order is still open
     */
    private function assertCancelledOrDeleted(int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }

        $state = $this->loadState($orderId);

        if ($state === null || $state === Order::STATE_CANCELED) {
            return;
        }

        $this->orderManagement->cancel($orderId);
        $state = $this->loadState($orderId);

        if ($state !== null && $state !== Order::STATE_CANCELED) {
            throw new LocalizedException(
                __('The order of the failed payment is still open (state %1).', $state)
            );
        }
    }

    /**
     * Load the current state of an order, null when it is deleted
     *
     * @param int $orderId
     * @return string|null
     */
    private function loadState(int $orderId): ?string
    {
        try {
            // The gateway cancels and deletes through the same repository, so its instance shows the change
            return (string)$this->orderRepository->get($orderId)->getState();
        } catch (NoSuchEntityException) {
            return null;
        }
    }
}
