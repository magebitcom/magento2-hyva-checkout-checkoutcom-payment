<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Session;

use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Points the checkout session at its latest Checkout.com payment attempt
 *
 * The attempt itself (state, payment id, order, retry hold) is stored durably by AttemptStore; the session only
 * keeps the attempt id, so the MB WAY status page can find the attempt of this session's order even when that
 * order is gone. It is never sent to the browser.
 */
class PaymentAttempt
{
    /**
     * Checkout session key of the attempt id
     */
    public const SESSION_KEY = 'checkoutcom_payment_attempt_id';

    /**
     * APM source of MB WAY payments
     */
    private const MBWAY_SOURCE = 'mbway';

    /**
     * @param CheckoutSession $checkoutSession
     * @param AttemptStore $store
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly AttemptStore $store,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Make an attempt the session's current one
     *
     * @param int $attemptId
     * @return void
     */
    public function remember(int $attemptId): void
    {
        $this->checkoutSession->setData(self::SESSION_KEY, $attemptId);
    }

    /**
     * Get the id of the session's current attempt
     *
     * @return int
     */
    public function getId(): int
    {
        return (int)$this->checkoutSession->getData(self::SESSION_KEY);
    }

    /**
     * Get the session's current attempt when it is the MB WAY attempt of the session's last order in this store
     *
     * Still available after that order was deleted (e.g. by the gateway's failed-payment handling), so the
     * status page can conclude.
     *
     * @return array|null
     */
    public function getMbWayAttempt(): ?array
    {
        $attemptId = $this->getId();
        $attempt = $attemptId > 0 ? $this->store->get($attemptId) : null;

        if ($attempt === null
            || ($attempt['source'] ?? null) !== self::MBWAY_SOURCE
            || empty($attempt['order_id'])
            || empty($attempt['payment_id'])
            || (int)$attempt['order_id'] !== (int)$this->checkoutSession->getLastOrderId()
            || (int)$attempt['store_id'] !== (int)$this->storeManager->getStore()->getId()
        ) {
            return null;
        }

        return $attempt;
    }

    /**
     * Forget the session's current attempt, only if it is the given one
     *
     * A newer attempt that replaced it in the meantime is left in place.
     *
     * @param int $attemptId
     * @return void
     */
    public function forget(int $attemptId): void
    {
        if ($attemptId > 0 && $this->getId() === $attemptId) {
            /** @noinspection PhpUndefinedMethodInspection */
            $this->checkoutSession->unsetData(self::SESSION_KEY);
        }
    }
}
