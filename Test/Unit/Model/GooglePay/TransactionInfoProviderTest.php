<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\GooglePay;

use Magebit\CheckoutComPayment\Model\GooglePay\TransactionInfoProvider;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Quote\Model\Quote;
use Magento\Framework\DataObject;
use PHPUnit\Framework\TestCase;

class TransactionInfoProviderTest extends TestCase
{
    public function testBuildsTheAuthorizePaymentsTransactionInfoFromTheQuoteTotals(): void
    {
        $quote = $this->createQuote([
            'subtotal' => $this->total('Subtotal', 100.0),
            'discount' => $this->total('Discount (SAVE10)', -10.0),
            'shipping' => $this->total('Shipping & Handling', 5.5),
            'tax' => $this->total('Tax', 0.0),
            'grand_total' => $this->total('Grand Total', 95.5),
        ]);

        $info = $this->createProvider('pt', 'LV')->get($quote);

        $this->assertSame([
            'totalPriceStatus' => 'FINAL',
            'totalPrice' => '95.50',
            'totalPriceLabel' => 'Total',
            'currencyCode' => 'EUR',
            'countryCode' => 'PT',
            'checkoutOption' => 'COMPLETE_IMMEDIATE_PURCHASE',
            'displayItems' => [
                ['label' => 'Subtotal', 'type' => 'SUBTOTAL', 'price' => '100.00', 'status' => 'FINAL'],
                ['label' => 'Discount (SAVE10)', 'type' => 'DISCOUNT', 'price' => '-10.00', 'status' => 'FINAL'],
                ['label' => 'Shipping & Handling', 'type' => 'LINE_ITEM', 'price' => '5.50', 'status' => 'FINAL'],
            ],
        ], $info);
        $this->assertMatchesRegularExpression('/^[0-9]+(\.[0-9][0-9])?$/', $info['totalPrice']);
    }

    public function testTheBindingMatchesOnlyTheSameQuoteCurrencyAndTotal(): void
    {
        $provider = $this->createProvider('', 'LV');
        $binding = $provider->getBinding($this->createQuote([]));

        $this->assertSame(['currency' => 'EUR', 'total' => '95.50'], array_slice($binding, 1));
        // The quote id itself is not sent to the browser
        $this->assertSame(64, strlen($binding['quote']));

        $this->assertTrue($provider->matchesBinding($this->createQuote([]), $binding));
        $this->assertFalse($provider->matchesBinding($this->createQuote([], 7, 96.5), $binding));
        $this->assertFalse($provider->matchesBinding($this->createQuote([], 7, 95.5, 'USD'), $binding));
        $this->assertFalse($provider->matchesBinding($this->createQuote([], 8), $binding));
        $this->assertFalse($provider->matchesBinding($this->createQuote([]), []));
        $this->assertFalse($provider->matchesBinding($this->createQuote([]), ['quote' => 1] + $binding));
    }

    public function testFallsBackToTheStoresDefaultCountry(): void
    {
        $this->assertSame('LV', $this->createProvider('', 'LV')->getAcquirerCountry(1));
    }

    private function createProvider(string $acquirerCountry, string $defaultCountry): TransactionInfoProvider
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnMap([
            [TransactionInfoProvider::XML_PATH_ACQUIRER_COUNTRY, 'store', 1, $acquirerCountry],
            ['general/country/default', 'store', 1, $defaultCountry],
        ]);

        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturn('crypt-key');

        return new TransactionInfoProvider($config, $deploymentConfig);
    }

    private function createQuote(array $totals, int $id = 7, float $grandTotal = 95.5, string $currency = 'EUR'): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getTotals', 'getStoreId', 'getId'])
            ->addMethods(['getGrandTotal', 'getQuoteCurrencyCode'])
            ->getMock();
        $quote->method('getTotals')->willReturn($totals);
        $quote->method('getStoreId')->willReturn(1);
        $quote->method('getId')->willReturn($id);
        $quote->method('getGrandTotal')->willReturn($grandTotal);
        $quote->method('getQuoteCurrencyCode')->willReturn($currency);

        return $quote;
    }

    private function total(string $title, float $value): DataObject
    {
        // Quote\Address\Total is a DataObject with these keys
        return new DataObject(['title' => $title, 'value' => $value]);
    }
}
