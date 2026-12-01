<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\GooglePay;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Config\ConfigOptionsListConstants;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\ScopeInterface;

/**
 * Builds the Google Pay TransactionInfo of a quote
 *
 * Follows Google Pay's request object reference for the Authorize Payments flow (callbackIntents
 * PAYMENT_AUTHORIZATION): a FINAL total with currency, the acquirer's country (required in the EEA and other
 * SCA countries), COMPLETE_IMMEDIATE_PURCHASE, and displayItems with a totalPriceLabel. All values come from the
 * quote's collected totals on the server.
 *
 * The acquirer country is `payment/checkoutcom_google_pay/acquirer_country`; checkoutcom/magento2 has no such
 * setting, so when it is empty the store's default country (`general/country/default`) is used.
 *
 * The binding (getBinding()) ties a payment sheet to the quote it was built for: the quote (signed with the
 * deployment's crypt key, so the browser never sees the quote id), the currency and the total. The browser sends it
 * back with the authorized payment, and the order is only placed when the current quote still matches it.
 */
class TransactionInfoProvider
{
    /**
     * Config path of the acquirer bank's country
     */
    public const XML_PATH_ACQUIRER_COUNTRY = 'payment/checkoutcom_google_pay/acquirer_country';

    /**
     * Config path of the store's default country
     */
    private const XML_PATH_DEFAULT_COUNTRY = 'general/country/default';

    /**
     * Quote total codes shown as display items, with their Google Pay display item type
     */
    private const DISPLAY_ITEM_TYPES = [
        'subtotal' => 'SUBTOTAL',
        'discount' => 'DISCOUNT',
        'shipping' => 'LINE_ITEM',
        'tax' => 'TAX',
    ];

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param DeploymentConfig $deploymentConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly DeploymentConfig $deploymentConfig
    ) {
    }

    /**
     * Get the binding of a payment sheet built for the quote: signed quote, currency and total
     *
     * @param CartInterface|Quote $quote
     * @return array{quote: string, currency: string, total: string}
     */
    public function getBinding(CartInterface $quote): array
    {
        return [
            'quote' => hash_hmac('sha256', 'googlepay-quote|' . (int)$quote->getId(), $this->getSecret()),
            'currency' => (string)$quote->getQuoteCurrencyCode(),
            'total' => $this->formatPrice(max(0.0, (float)$quote->getGrandTotal())),
        ];
    }

    /**
     * Whether a binding sent back by the browser still matches the quote
     *
     * @param CartInterface|Quote $quote
     * @param mixed $binding
     * @return bool
     */
    public function matchesBinding(CartInterface $quote, mixed $binding): bool
    {
        if (!is_array($binding)
            || !is_string($binding['quote'] ?? null)
            || !is_string($binding['currency'] ?? null)
            || !is_string($binding['total'] ?? null)
        ) {
            return false;
        }

        $expected = $this->getBinding($quote);

        return hash_equals($expected['quote'], $binding['quote'])
            && $binding['currency'] === $expected['currency']
            && $binding['total'] === $expected['total'];
    }

    /**
     * Get the secret the quote binding is signed with
     *
     * @return string
     */
    private function getSecret(): string
    {
        $key = (string)$this->deploymentConfig->get(ConfigOptionsListConstants::CONFIG_PATH_CRYPT_KEY);

        return $key !== '' ? $key : 'magebit-checkoutcom-googlepay';
    }

    /**
     * Get the TransactionInfo of a quote
     *
     * @param CartInterface|Quote $quote
     * @return array
     */
    public function get(CartInterface $quote): array
    {
        $displayItems = [];

        foreach ($quote->getTotals() as $code => $total) {
            if (!isset(self::DISPLAY_ITEM_TYPES[$code])) {
                continue;
            }

            $value = (float)$total->getValue();

            if ($code !== 'subtotal' && abs($value) < 0.005) {
                continue;
            }

            $displayItems[] = [
                'label' => (string)$total->getTitle() ?: ucfirst($code),
                'type' => self::DISPLAY_ITEM_TYPES[$code],
                'price' => $this->formatPrice($value),
                'status' => 'FINAL',
            ];
        }

        return [
            'totalPriceStatus' => 'FINAL',
            'totalPrice' => $this->formatPrice(max(0.0, (float)$quote->getGrandTotal())),
            'totalPriceLabel' => (string)__('Total'),
            'currencyCode' => (string)$quote->getQuoteCurrencyCode(),
            'countryCode' => $this->getAcquirerCountry((int)$quote->getStoreId()),
            'checkoutOption' => 'COMPLETE_IMMEDIATE_PURCHASE',
            'displayItems' => $displayItems,
        ];
    }

    /**
     * Get the acquirer bank's country: the configured one, else the store's default country
     *
     * @param int $storeId
     * @return string ISO 3166-1 alpha-2 code
     */
    public function getAcquirerCountry(int $storeId): string
    {
        $country = (string)$this->scopeConfig->getValue(
            self::XML_PATH_ACQUIRER_COUNTRY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        if ($country === '') {
            $country = (string)$this->scopeConfig->getValue(
                self::XML_PATH_DEFAULT_COUNTRY,
                ScopeInterface::SCOPE_STORE,
                $storeId
            );
        }

        return strtoupper($country);
    }

    /**
     * Format an amount as Google Pay expects: digits with two decimals, a minus sign only for negative values
     *
     * @param float $amount
     * @return string
     */
    private function formatPrice(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
