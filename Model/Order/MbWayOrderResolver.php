<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Order;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Resolves the MB WAY order placed in the current checkout session
 *
 * The order is loaded by the session's last order entity id, never by increment id (increment ids can repeat
 * across stores), and is only returned when it belongs to the current store, to the session's last quote and
 * was paid with the Checkout.com alternative payment method using the MB WAY source.
 */
class MbWayOrderResolver
{
    /**
     * Payment method code of Checkout.com alternative payment methods
     */
    public const METHOD_CODE = 'checkoutcom_apm';

    /**
     * Payment additional information key the Checkout.com module stores the APM source in
     * (CheckoutCom\Magento2\Helper\Utilities::setPaymentData())
     */
    public const APM_SOURCE_KEY = 'method_id';

    /**
     * APM source of MB WAY payments
     */
    public const MBWAY_SOURCE = 'mbway';

    /**
     * @param CheckoutSession $checkoutSession
     * @param OrderRepositoryInterface $orderRepository
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Get the session's last order if it is this session's MB WAY order in the current store
     *
     * @return OrderInterface|null
     */
    public function resolve(): ?OrderInterface
    {
        $orderId = (int)$this->checkoutSession->getLastOrderId();
        $quoteId = (int)$this->checkoutSession->getLastQuoteId();

        if ($orderId <= 0 || $quoteId <= 0) {
            return null;
        }

        try {
            $order = $this->orderRepository->get($orderId);
            $storeId = (int)$this->storeManager->getStore()->getId();
        } catch (LocalizedException) {
            // Covers NoSuchEntityException: the order was deleted, e.g. after a failed payment
            return null;
        }

        if ((int)$order->getEntityId() !== $orderId
            || (int)$order->getStoreId() !== $storeId
            || (int)$order->getQuoteId() !== $quoteId
        ) {
            return null;
        }

        return $this->isMbWayPayment($order) ? $order : null;
    }

    /**
     * Check whether the order was paid with the Checkout.com APM method using the MB WAY source
     *
     * @param OrderInterface $order
     * @return bool
     */
    public function isMbWayPayment(OrderInterface $order): bool
    {
        $payment = $order->getPayment();

        if (!$payment || $payment->getMethod() !== self::METHOD_CODE) {
            return false;
        }

        $additionalInformation = $payment->getAdditionalInformation();

        return is_array($additionalInformation)
            && ($additionalInformation[self::APM_SOURCE_KEY] ?? null) === self::MBWAY_SOURCE;
    }
}
