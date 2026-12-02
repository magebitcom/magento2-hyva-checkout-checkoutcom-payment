<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\ApplePay;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\Checks\SpecificationFactory;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\ScopeInterface;

/**
 * Whether Apple Pay can be used from the cart and minicart express buttons
 *
 * The gateway's ApplePayMethod::isAvailable() also requires "enabled_on_checkout", which only drives the button on
 * the checkout page, so a store offering Apple Pay on the cart or minicart only would refuse every express order.
 * This follows checkoutcom/magento2's own ApiPaymentMethodGuard (7.6.3) for Apple Pay instead: the method must be
 * active and pass Magento's country, currency, order total and zero total checks; and, for the express buttons,
 * at least one of them must be enabled.
 */
class ExpressAvailability
{
    /**
     * Payment method code of Apple Pay
     */
    public const METHOD_CODE = 'checkoutcom_apple_pay';

    /**
     * Configuration of the Checkout.com module and of the Apple Pay express buttons
     */
    private const CONFIG_MODULE_ACTIVE = 'settings/checkoutcom_configuration/active';
    private const CONFIG_ENABLED_ON_CART = 'payment/checkoutcom_apple_pay/enabled_on_cart';
    private const CONFIG_ENABLED_ON_MINICART = 'payment/checkoutcom_apple_pay/enabled_on_minicart';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param PaymentHelper $paymentHelper
     * @param SpecificationFactory $methodSpecificationFactory
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly PaymentHelper $paymentHelper,
        private readonly SpecificationFactory $methodSpecificationFactory
    ) {
    }

    /**
     * Check whether an Apple Pay express order may be placed for the quote
     *
     * @param Quote $quote
     * @return bool
     * @throws LocalizedException
     */
    public function isAvailable(Quote $quote): bool
    {
        $storeId = (int)$quote->getStoreId();

        if (!$quote->getId() || !$quote->getItemsCount()) {
            return false;
        }

        if (!$this->isFlagSet(self::CONFIG_MODULE_ACTIVE, $storeId)) {
            return false;
        }

        if (!$this->isFlagSet(self::CONFIG_ENABLED_ON_CART, $storeId)
            && !$this->isFlagSet(self::CONFIG_ENABLED_ON_MINICART, $storeId)
        ) {
            return false;
        }

        $method = $this->paymentHelper->getMethodInstance(self::METHOD_CODE);

        if (!$method->isActive($storeId)) {
            return false;
        }

        return $this->methodSpecificationFactory->create([
            MethodInterface::CHECK_USE_FOR_COUNTRY,
            MethodInterface::CHECK_USE_FOR_CURRENCY,
            MethodInterface::CHECK_ORDER_TOTAL_MIN_MAX,
            MethodInterface::CHECK_ZERO_TOTAL,
        ])->isApplicable($method, $quote);
    }

    /**
     * Read a store-scope flag
     *
     * @param string $path
     * @param int $storeId
     * @return bool
     */
    private function isFlagSet(string $path, int $storeId): bool
    {
        return (bool)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
