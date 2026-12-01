<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Attempt;

use Checkout\CheckoutApiException;
use Checkout\Payments\PaymentsClient;
use Checkout\Payments\PaymentsQueryFilter;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GatewayPaymentsTest extends TestCase
{
    private PaymentsClient|MockObject $payments;

    protected function setUp(): void
    {
        $this->payments = $this->createMock(PaymentsClient::class);
    }

    public function testClassifiesStatusesConservatively(): void
    {
        foreach (['Declined', 'Canceled', 'Expired', 'Voided', 'Refunded'] as $status) {
            $this->assertSame(GatewayPayments::OUTCOME_UNPAID, GatewayPayments::classify($status), $status);
        }

        foreach (['Pending', 'Retry Scheduled'] as $status) {
            $this->assertSame(GatewayPayments::OUTCOME_PENDING, GatewayPayments::classify($status), $status);
        }

        // Anything else, including an unknown status, keeps money possibly taken
        foreach (['Authorized', 'Captured', 'Partially Refunded', 'Card Verified', 'Something new'] as $status) {
            $this->assertSame(GatewayPayments::OUTCOME_PAID, GatewayPayments::classify($status), $status);
        }
    }

    public function testReadsTheOutcomeOfTheReversalAction(): void
    {
        $this->payments->method('getPaymentActions')->with('pay_1')->willReturn(['items' => [
            ['id' => 'act_auth', 'type' => 'Authorization', 'approved' => true],
            ['id' => 'act_void', 'type' => 'Void', 'approved' => false],
        ]]);

        $gateway = $this->createGateway();

        $this->assertSame(GatewayPayments::OUTCOME_PAID, $gateway->getActionOutcome('pay_1', 'act_void'));
        $this->assertSame(GatewayPayments::OUTCOME_PENDING, $gateway->getActionOutcome('pay_1', 'act_other'));
    }

    public function testSearchesByReferenceAndReportsFailuresAsUnknown(): void
    {
        $this->payments->expects($this->once())->method('getPaymentsList')
            ->with($this->callback(fn (PaymentsQueryFilter $filter) => $filter->reference === '000000100'))
            ->willReturn(['data' => [
                ['id' => 'pay_1', 'reference' => '000000100', 'status' => 'Authorized'],
                ['id' => 'pay_2', 'reference' => '000000101', 'status' => 'Authorized'],
            ]]);
        $this->payments->method('getPaymentDetails')->willThrowException(new CheckoutApiException('down'));

        $gateway = $this->createGateway();

        $this->assertSame(
            [['id' => 'pay_1', 'reference' => '000000100', 'status' => 'Authorized']],
            $gateway->findByReference('000000100')
        );
        $this->assertNull($gateway->getDetails('pay_1'));
    }

    private function createGateway(): GatewayPayments
    {
        $checkoutApi = new class ($this->payments) {
            public function __construct(private readonly PaymentsClient $payments)
            {
            }

            public function getPaymentsClient(): PaymentsClient
            {
                return $this->payments;
            }
        };

        $api = $this->createMock(ApiHandlerService::class);
        $api->method('init')->willReturnSelf();
        $api->method('getCheckoutApi')->willReturn($checkoutApi);

        $store = $this->createMock(StoreInterface::class);
        $store->method('getCode')->willReturn('default');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new GatewayPayments($api, $storeManager, $this->createMock(LoggerInterface::class));
    }
}
