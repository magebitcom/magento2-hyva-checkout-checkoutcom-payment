<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Plugin\Method;

use CheckoutCom\Magento2\Gateway\Config\Loader;
use CheckoutCom\Magento2\Model\Methods\AlternativePaymentMethod;
use Magebit\CheckoutComPayment\Model\Apm\MbWayAvailability;
use Magebit\CheckoutComPayment\Plugin\Method\MbWayApmAvailabilityPlugin;
use Magento\Backend\Model\Auth\Session as BackendAuthSession;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Event\ManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use PHPUnit\Framework\TestCase;

class MbWayApmAvailabilityPluginTest extends TestCase
{
    private bool $mbWayEnabled = true;
    private bool $adminLoggedIn = false;
    private bool $observerAllows = true;

    public function testMbWayAloneMakesTheApmMethodAvailableForAnEligibleQuote(): void
    {
        // The gateway counted no legacy APM (MB WAY is not in its etc/apm.xml) and answered false
        $this->assertTrue($this->afterIsAvailable(false, $this->createQuote('PT', 'EUR')));
    }

    public function testNotForAnotherCountryOrCurrencyOrWhenDisabled(): void
    {
        $this->assertFalse($this->afterIsAvailable(false, $this->createQuote('ES', 'EUR')));
        $this->assertFalse($this->afterIsAvailable(false, $this->createQuote('PT', 'USD')));
        $this->assertFalse($this->afterIsAvailable(false, $this->createQuote('', 'EUR')));

        $this->mbWayEnabled = false;
        $this->assertFalse($this->afterIsAvailable(false, $this->createQuote('PT', 'EUR')));
    }

    public function testKeepsTheGatewaysOtherConditions(): void
    {
        $quote = $this->createQuote('PT', 'EUR');

        $this->assertFalse($this->afterIsAvailable(false, $quote, moduleActive: false));
        $this->assertFalse($this->afterIsAvailable(false, $quote, methodActive: false));

        $this->adminLoggedIn = true;
        $this->assertFalse($this->afterIsAvailable(false, $quote));

        $this->adminLoggedIn = false;
        $this->observerAllows = false;
        $this->assertFalse($this->afterIsAvailable(false, $quote));
    }

    public function testNeverHidesWhatTheGatewayOffers(): void
    {
        $this->mbWayEnabled = false;

        $this->assertTrue($this->afterIsAvailable(true, $this->createQuote('ES', 'USD')));
    }

    private function afterIsAvailable(
        bool $gatewayResult,
        Quote $quote,
        bool $moduleActive = true,
        bool $methodActive = true
    ): bool {
        $subject = $this->createMock(AlternativePaymentMethod::class);
        $subject->method('isModuleActive')->willReturn($moduleActive);
        $subject->method('isActive')->willReturn($methodActive);

        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('isSetFlag')->with(MbWayAvailability::XML_PATH_ENABLED)->willReturnCallback(
            fn () => $this->mbWayEnabled
        );
        $loader = $this->createMock(Loader::class);
        $loader->method('loadApmList')->with(Loader::APM_FLOW_FILE_NAME)->willReturn([
            ['value' => 'ideal', 'currencies' => 'EUR', 'countries' => 'NL'],
            ['value' => 'mbway', 'currencies' => 'EUR', 'countries' => 'PT'],
        ]);

        $backend = $this->createMock(BackendAuthSession::class);
        $backend->method('isLoggedIn')->willReturnCallback(fn () => $this->adminLoggedIn);
        $events = $this->createMock(ManagerInterface::class);
        $events->method('dispatch')->willReturnCallback(function (string $name, array $data) {
            $this->assertSame('payment_method_is_active', $name);
            $data['result']->setData('is_available', $this->observerAllows);
        });
        $factory = $this->createMock(DataObjectFactory::class);
        $factory->method('create')->willReturnCallback(fn () => new DataObject());

        $plugin = new MbWayApmAvailabilityPlugin(
            new MbWayAvailability($config, $loader),
            $this->createMock(CheckoutSession::class),
            $backend,
            $events,
            $factory
        );

        return $plugin->afterIsAvailable($subject, $gatewayResult, $quote);
    }

    private function createQuote(string $country, string $currency): Quote
    {
        $address = $this->createMock(Address::class);
        $address->method('getCountryId')->willReturn($country);

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getBillingAddress', 'getStoreId'])
            ->addMethods(['getQuoteCurrencyCode'])
            ->getMock();
        $quote->method('getBillingAddress')->willReturn($address);
        $quote->method('getStoreId')->willReturn(1);
        $quote->method('getQuoteCurrencyCode')->willReturn($currency);

        return $quote;
    }
}
