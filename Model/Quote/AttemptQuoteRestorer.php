<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Quote;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Gives the shopper back the cart of a failed payment attempt
 *
 * Unlike Checkout Session::restoreQuote(), which reactivates the quote of whatever order the session last
 * recorded (in payment-first mode that can be a previous, successful purchase), this only ever reactivates the
 * quote it is given: the quote of the order the failed attempt created. It never replaces another cart the
 * shopper started meanwhile: when the session (or, for a customer, the account) already has a different active
 * cart with items, the old quote stays inactive.
 */
class AttemptQuoteRestorer
{
    /**
     * The quote was reactivated
     */
    public const RESTORED = 'restored';

    /**
     * The quote was already active
     */
    public const ALREADY_ACTIVE = 'already_active';

    /**
     * The shopper has another active cart with items; the quote was left inactive
     */
    public const KEPT_OTHER_CART = 'kept_other_cart';

    /**
     * There is no such quote, or it does not belong to the given order
     */
    public const NOT_FOUND = 'not_found';

    /**
     * @param CartRepositoryInterface $cartRepository
     * @param CheckoutSession $checkoutSession
     * @param EventManager $eventManager
     */
    public function __construct(
        private readonly CartRepositoryInterface $cartRepository,
        private readonly CheckoutSession $checkoutSession,
        private readonly EventManager $eventManager
    ) {
    }

    /**
     * Reactivate the quote of a failed attempt
     *
     * @param int $quoteId quote the failed attempt's order was created from
     * @param OrderInterface|null $order the order the failed attempt created, when it still exists
     * @param bool $attachToSession make it the current session's quote (false outside the shopper's request,
     *                              e.g. on the webhook path)
     * @return string one of the result constants
     */
    public function restore(int $quoteId, ?OrderInterface $order = null, bool $attachToSession = true): string
    {
        if ($quoteId <= 0 || ($order !== null && (int)$order->getQuoteId() !== $quoteId)) {
            return self::NOT_FOUND;
        }

        try {
            $quote = $this->cartRepository->get($quoteId);
        } catch (NoSuchEntityException) {
            return self::NOT_FOUND;
        }

        if ($quote->getIsActive()) {
            return self::ALREADY_ACTIVE;
        }

        if ($this->hasOtherActiveCart($quote, $attachToSession)) {
            return self::KEPT_OTHER_CART;
        }

        // Same steps as Checkout Session::restoreQuote(), for this quote only
        $quote->setIsActive(1)->setReservedOrderId(null);
        $this->cartRepository->save($quote);

        if ($attachToSession) {
            $this->checkoutSession->replaceQuote($quote);
            /** @noinspection PhpUndefinedMethodInspection */
            $this->checkoutSession->unsLastRealOrderId();
        }

        if ($order !== null) {
            $this->eventManager->dispatch('restore_quote', ['order' => $order, 'quote' => $quote]);
        }

        return self::RESTORED;
    }

    /**
     * Whether the shopper started another cart with items since the attempt
     *
     * @param CartInterface|Quote $quote
     * @param bool $checkSession
     * @return bool
     */
    private function hasOtherActiveCart(CartInterface $quote, bool $checkSession): bool
    {
        $sessionQuoteId = $checkSession ? (int)$this->checkoutSession->getQuoteId() : 0;

        if ($sessionQuoteId > 0 && $sessionQuoteId !== (int)$quote->getId()) {
            try {
                if ($this->hasItems($this->cartRepository->getActive($sessionQuoteId))) {
                    return true;
                }
            } catch (NoSuchEntityException) {
                // The session's quote is gone or inactive: nothing to keep
            }
        }

        $customerId = (int)$quote->getCustomerId();

        if ($customerId > 0) {
            try {
                $customerQuote = $this->cartRepository->getActiveForCustomer($customerId);

                return (int)$customerQuote->getId() !== (int)$quote->getId() && $this->hasItems($customerQuote);
            } catch (NoSuchEntityException) {
                return false;
            }
        }

        return false;
    }

    /**
     * Whether a cart has items
     *
     * @param CartInterface $quote
     * @return bool
     */
    private function hasItems(CartInterface $quote): bool
    {
        return (int)$quote->getItemsCount() > 0;
    }
}
