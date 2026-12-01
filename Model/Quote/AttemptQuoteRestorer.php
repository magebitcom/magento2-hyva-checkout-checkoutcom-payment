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
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Gives the shopper back the cart of a failed payment attempt
 *
 * Unlike Checkout Session::restoreQuote(), which reactivates the quote of whatever order the session last
 * recorded (in payment-first mode that can be a previous, successful purchase), this only ever reactivates the
 * quote it is given: the quote of the order the failed attempt created.
 */
class AttemptQuoteRestorer
{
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
     * Reactivate the quote of a failed attempt and make it the session quote
     *
     * A quote that is still active is left as it is, so calling this again is harmless. When the session
     * already holds another active cart with items (the shopper started a new cart, e.g. while a late MB WAY
     * decline arrived in an old status tab), that newer cart is kept and the old quote stays inactive.
     *
     * @param int $quoteId quote the failed attempt's order was created from
     * @param OrderInterface|null $order the order the failed attempt created, when it still exists
     * @return bool whether the quote was reactivated
     */
    public function restore(int $quoteId, ?OrderInterface $order = null): bool
    {
        if ($quoteId <= 0) {
            return false;
        }

        if ($order !== null && (int)$order->getQuoteId() !== $quoteId) {
            return false;
        }

        try {
            $quote = $this->cartRepository->get($quoteId);
        } catch (NoSuchEntityException) {
            return false;
        }

        if ($quote->getIsActive() || $this->hasOtherActiveCart($quoteId)) {
            return false;
        }

        // Same steps as Checkout Session::restoreQuote(), for this quote only
        $quote->setIsActive(1)->setReservedOrderId(null);
        $this->cartRepository->save($quote);
        $this->checkoutSession->replaceQuote($quote);
        /** @noinspection PhpUndefinedMethodInspection */
        $this->checkoutSession->unsLastRealOrderId();

        if ($order !== null) {
            $this->eventManager->dispatch('restore_quote', ['order' => $order, 'quote' => $quote]);
        }

        return true;
    }

    /**
     * Whether the checkout session holds an active cart with items other than the given quote
     *
     * @param int $quoteId
     * @return bool
     */
    public function hasOtherActiveCart(int $quoteId): bool
    {
        $sessionQuoteId = (int)$this->checkoutSession->getQuoteId();

        if ($sessionQuoteId <= 0 || $sessionQuoteId === $quoteId) {
            return false;
        }

        try {
            $sessionQuote = $this->cartRepository->get($sessionQuoteId);
        } catch (NoSuchEntityException) {
            return false;
        }

        return $sessionQuote->getIsActive() && (int)$sessionQuote->getItemsCount() > 0;
    }

    /**
     * Take the quote of a payment that was accepted without a completed order out of use
     *
     * The quote is deactivated and, when it is the session's cart, detached from the checkout session so the
     * shopper starts with a new, empty cart: it can no longer be submitted, or paid for a second time.
     * The given quote object itself is changed, so a later save of it keeps it inactive.
     *
     * @param CartInterface $quote
     * @return void
     */
    public function release(CartInterface $quote): void
    {
        if ($quote->getIsActive()) {
            $quote->setIsActive(false);
            $this->cartRepository->save($quote);
        }

        if ((int)$this->checkoutSession->getQuoteId() === (int)$quote->getId()) {
            $this->checkoutSession->clearQuote();
        }
    }
}
