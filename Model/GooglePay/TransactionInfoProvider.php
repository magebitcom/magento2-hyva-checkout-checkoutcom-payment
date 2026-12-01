<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\GooglePay;

use Magento\Framework\App\Config\ScopeConfigInterface;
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
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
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
