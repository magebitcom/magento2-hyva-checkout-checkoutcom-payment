<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\ApplePay;

use Magebit\CheckoutComPayment\Model\ApplePay\ExpressAvailability;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Payment\Model\Checks\Composite;
use Magento\Payment\Model\Checks\SpecificationFactory;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;

class ExpressAvailabilityTest extends TestCase
{
    private const STORE_ID = 3;

    public function testCartButtonWithCheckoutButtonDisabled(): void
    {
        $availability = $this->createAvailability([
            'settings/checkoutcom_configuration/active' => '1',
            'payment/checkoutcom_apple_pay/enabled_on_cart' => '1',
            'payment/checkoutcom_apple_pay/enabled_on_minicart' => '0',
            'payment/checkoutcom_apple_pay/enabled_on_checkout' => '0',
        ]);

        $this->assertTrue($availability->isAvailable($this->createQuote()));
    }

    public function testMinicartButtonOnly(): void
    {
        $availability = $this->createAvailability([
            'settings/checkoutcom_configuration/active' => '1',
            'payment/checkoutcom_apple_pay/enabled_on_minicart' => '1',
        ]);

        $this->assertTrue($availability->isAvailable($this->createQuote()));
    }

    public function testNoExpressButtonEnabled(): void
    {
        $availability = $this->createAvailability([
            'settings/checkoutcom_configuration/active' => '1',
            'payment/checkoutcom_apple_pay/enabled_on_checkout' => '1',
        ]);

        $this->assertFalse($availability->isAvailable($this->createQuote()));
    }

    public function testModuleInactive(): void
    {
        $availability = $this->createAvailability([
            'payment/checkoutcom_apple_pay/enabled_on_cart' => '1',
        ]);

        $this->assertFalse($availability->isAvailable($this->createQuote()));
    }

    public function testMethodInactive(): void
    {
        $availability = $this->createAvailability([
            'settings/checkoutcom_configuration/active' => '1',
            'payment/checkoutcom_apple_pay/enabled_on_cart' => '1',
        ], methodActive: false);

        $this->assertFalse($availability->isAvailable($this->createQuote()));
    }

    public function testQuoteFailsTheCountryCurrencyOrTotalChecks(): void
    {
        $availability = $this->createAvailability([
            'settings/checkoutcom_configuration/active' => '1',
            'payment/checkoutcom_apple_pay/enabled_on_cart' => '1',
        ], applicable: false);

        $this->assertFalse($availability->isAvailable($this->createQuote()));
    }

    public function testEmptyQuote(): void
    {
        $availability = $this->createAvailability([
            'settings/checkoutcom_configuration/active' => '1',
            'payment/checkoutcom_apple_pay/enabled_on_cart' => '1',
        ]);

        $this->assertFalse($availability->isAvailable($this->createQuote(0)));
    }

    private function createAvailability(
        array $config,
        bool $methodActive = true,
        bool $applicable = true
    ): ExpressAvailability {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            function (string $path, string $scope, $storeId) use ($config) {
                $this->assertSame('store', $scope);
                $this->assertSame(self::STORE_ID, $storeId);
                $this->assertNotSame('payment/checkoutcom_apple_pay/enabled_on_checkout', $path);

                return $config[$path] ?? null;
            }
        );

        $method = $this->createMock(MethodInterface::class);
        $method->method('isActive')->with(self::STORE_ID)->willReturn($methodActive);
        $method->expects($this->never())->method('isAvailable');

        $paymentHelper = $this->createMock(PaymentHelper::class);
        $paymentHelper->method('getMethodInstance')->with('checkoutcom_apple_pay')->willReturn($method);

        $check = $this->createMock(Composite::class);
        $check->method('isApplicable')->willReturn($applicable);
        $specificationFactory = $this->createMock(SpecificationFactory::class);
        $specificationFactory->method('create')->willReturn($check);

        return new ExpressAvailability($scopeConfig, $paymentHelper, $specificationFactory);
    }

    private function createQuote(int $itemsCount = 2): Quote
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn(5);
        $quote->method('getStoreId')->willReturn(self::STORE_ID);
        $quote->method('getItemsCount')->willReturn($itemsCount);

        return $quote;
    }
}
