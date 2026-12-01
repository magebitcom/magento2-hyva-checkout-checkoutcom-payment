<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Payment;

use Checkout\CheckoutApiException;
use Checkout\Payments\PaymentsClient;
use Checkout\Payments\RefundRequest;
use Checkout\Payments\VoidRequest;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use Magebit\CheckoutComPayment\Model\Payment\PaymentReversal;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PaymentReversalTest extends TestCase
{
    private const VALID = ['http_metadata' => 'valid'];

    private PaymentsClient|MockObject $payments;
    private ApiHandlerService|MockObject $api;

    protected function setUp(): void
    {
        $this->payments = $this->createMock(PaymentsClient::class);
        // Checkout\CheckoutApi is final; ApiHandlerService::getCheckoutApi() declares no return type
        $checkoutApi = new class ($this->payments) {
            public function __construct(private readonly PaymentsClient $payments)
            {
            }

            public function getPaymentsClient(): PaymentsClient
            {
                return $this->payments;
            }
        };

        $this->api = $this->createMock(ApiHandlerService::class);
        $this->api->method('init')->with('default', 'store')->willReturnSelf();
        $this->api->method('getCheckoutApi')->willReturn($checkoutApi);
        $this->api->method('isValidResponse')->willReturnCallback(fn (array $response) => $response === self::VALID);
    }

    public function testVoidsAnAuthorisedPayment(): void
    {
        $this->payments->expects($this->once())->method('voidPayment')
            ->with('pay_1', $this->callback(fn (VoidRequest $request) => $request->reference === '000000042'))
            ->willReturn(self::VALID);
        $this->payments->expects($this->never())->method('refundPayment');

        $this->assertTrue($this->createReversal()->reverse('pay_1', 'Authorized', '000000042'));
    }

    public function testRefundsWhenTheVoidFails(): void
    {
        $this->payments->expects($this->once())->method('voidPayment')
            ->willThrowException(new CheckoutApiException('already captured'));
        $this->payments->expects($this->once())->method('refundPayment')
            ->with('pay_1', $this->callback(fn (RefundRequest $request) => $request->amount === null))
            ->willReturn(self::VALID);

        $this->assertTrue($this->createReversal()->reverse('pay_1', 'Authorized', '000000042'));
    }

    public function testRefundsACapturedPaymentWithoutVoiding(): void
    {
        $this->payments->expects($this->never())->method('voidPayment');
        $this->payments->expects($this->once())->method('refundPayment')->willReturn(self::VALID);

        $this->assertTrue($this->createReversal()->reverse('pay_1', 'Captured', '000000042'));
    }

    public function testFailsWhenNeitherTheVoidNorTheRefundIsAccepted(): void
    {
        $this->payments->method('voidPayment')->willReturn(['http_metadata' => 'rejected']);
        $this->payments->method('refundPayment')->willThrowException(new CheckoutApiException('refused'));

        $this->assertFalse($this->createReversal()->reverse('pay_1', 'Authorized', '000000042'));
    }

    public function testFailsWithoutAPaymentId(): void
    {
        $this->payments->expects($this->never())->method('voidPayment');

        $this->assertFalse($this->createReversal()->reverse('', 'Authorized', '000000042'));
    }

    private function createReversal(): PaymentReversal
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getCode')->willReturn('default');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new PaymentReversal($this->api, $storeManager, $this->createMock(LoggerInterface::class));
    }
}
