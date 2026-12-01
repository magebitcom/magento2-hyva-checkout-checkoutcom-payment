<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Apm;

use CheckoutCom\Magento2\Gateway\Config\Loader;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Whether MB WAY can be offered for a quote
 *
 * MB WAY is enabled with this module's "Enable MB WAY" setting. Its currencies and countries come from the
 * gateway's own MB WAY definition (etc/apm_flow.xml: EUR, Portugal), checked like the gateway checks every other APM
 * (quote currency, billing country).
 */
class MbWayAvailability
{
    /**
     * Configuration path of the MB WAY switch
     */
    public const XML_PATH_ENABLED = 'payment/checkoutcom_apm/mbway_enabled';

    /**
     * APM id of MB WAY
     */
    private const MBWAY = 'mbway';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param Loader $loader
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Loader $loader
    ) {
    }

    /**
     * Whether MB WAY is enabled and eligible for the quote's currency and billing country
     *
     * @param CartInterface $quote
     * @return bool
     */
    public function isAvailable(CartInterface $quote): bool
    {
        if (!$this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE, $quote->getStoreId())) {
            return false;
        }

        $definition = $this->getDefinition();
        $country = (string)$quote->getBillingAddress()?->getCountryId();
        $currency = (string)$quote->getQuoteCurrencyCode();

        return $definition !== null
            && $country !== ''
            && $currency !== ''
            && in_array($country, $this->split($definition['countries'] ?? ''), true)
            && in_array($currency, $this->split($definition['currencies'] ?? ''), true);
    }

    /**
     * Get the gateway's MB WAY definition
     *
     * @return array|null
     */
    private function getDefinition(): ?array
    {
        foreach ($this->loader->loadApmList(Loader::APM_FLOW_FILE_NAME) as $apm) {
            if (($apm['value'] ?? null) === self::MBWAY) {
                return $apm;
            }
        }

        return null;
    }

    /**
     * Split a comma-separated list
     *
     * @param mixed $list
     * @return string[]
     */
    private function split(mixed $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', is_string($list) ? $list : ''))));
    }
}
