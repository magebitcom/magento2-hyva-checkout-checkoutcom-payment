<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Payment;

use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Service\QuoteHandlerService;
use Magento\Quote\Api\Data\CartInterface;

/**
 * Converts an amount to the integer minor units Checkout.com expects
 *
 * Uses the gateway's own conversion (Utilities::formatDecimals() and QuoteHandlerService::amountToGateway(), which
 * applies the configured x1 / x1000 currencies and x100 otherwise), then rounds to an integer: the gateway returns
 * a float, and e.g. 10.03 * 100 is 1002.9999999999999 in floating point.
 */
class GatewayAmount
{
    /**
     * @param QuoteHandlerService $quoteHandler
     * @param Utilities $utilities
     */
    public function __construct(
        private readonly QuoteHandlerService $quoteHandler,
        private readonly Utilities $utilities
    ) {
    }

    /**
     * Get the amount in the quote currency's minor units
     *
     * @param float $amount
     * @param CartInterface $quote
     * @return int
     */
    public function toMinorUnits(float $amount, CartInterface $quote): int
    {
        return (int)round(
            (float)$this->quoteHandler->amountToGateway($this->utilities->formatDecimals($amount), $quote)
        );
    }
}
