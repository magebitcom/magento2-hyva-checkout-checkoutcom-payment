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
    private array $storeCodes = [];
    private array $initCodes = [];

    protected function setUp(): void
    {
        $this->payments = $this->createMock(PaymentsClient::class);
    }

    public function testClassifiesStatusesConservatively(): void
    {
        foreach (['Declined', 'Canceled', 'Expired', 'Voided'] as $status) {
            $this->assertSame(GatewayPayments::OUTCOME_UNPAID, GatewayPayments::classify($status), $status);
        }

        foreach (['Pending', 'Retry Scheduled'] as $status) {
            $this->assertSame(GatewayPayments::OUTCOME_PENDING, GatewayPayments::classify($status), $status);
        }

        // Anything else, including an unknown status, keeps money possibly taken
        // A refunded payment was taken: it is "given back" for a reversal (isGivenBack()), not a failed payment
        foreach (['Authorized', 'Captured', 'Refunded', 'Partially Refunded', 'Card Verified', 'Something new'] as $status) {
            $this->assertSame(GatewayPayments::OUTCOME_PAID, GatewayPayments::classify($status), $status);
        }
    }

    public function testATerminalStatusWithMoneyCapturedIsNotUnpaid(): void
    {
        $this->assertSame(GatewayPayments::OUTCOME_UNPAID, GatewayPayments::classifyDetails(['status' => 'Expired']));
        $this->assertSame(
            GatewayPayments::OUTCOME_UNPAID,
            GatewayPayments::classifyDetails(['status' => 'Voided', 'balances' => ['total_captured' => 0]])
        );
        $this->assertSame(
            GatewayPayments::OUTCOME_PAID,
            GatewayPayments::classifyDetails(['status' => 'Canceled', 'balances' => ['total_captured' => 1003]])
        );
        $this->assertSame(GatewayPayments::OUTCOME_PAID, GatewayPayments::classifyDetails(['status' => 'Authorized']));
    }

    public function testGivenBackOnlyWhenVoidedOrRefundedInFull(): void
    {
        $this->assertTrue(GatewayPayments::isGivenBack(['status' => 'Voided']));
        $this->assertTrue(GatewayPayments::isGivenBack([
            'status' => 'Refunded',
            'balances' => ['total_captured' => 1003, 'total_refunded' => 1003],
        ]));
        $this->assertFalse(GatewayPayments::isGivenBack([
            'status' => 'Refunded',
            'balances' => ['total_captured' => 1003, 'total_refunded' => 500],
        ]));
        $this->assertFalse(GatewayPayments::isGivenBack(['status' => 'Partially Refunded']));
        $this->assertFalse(GatewayPayments::isGivenBack(['status' => 'Captured']));
    }

    public function testOwnershipIsProvenByTheAttemptKeyOrByReferenceAmountCurrencyAndTime(): void
    {
        $attempt = [
            'idempotency_key' => 'mbcko-7-abc',
            'reference' => '000000100',
            'amount_minor' => 1003,
            'currency' => 'EUR',
            'started_at_ts' => strtotime('2025-01-01T10:00:00Z'),
        ];
        $legacy = [
            'reference' => '000000100',
            'amount' => 1003,
            'currency' => 'EUR',
            'requested_on' => '2025-01-01T10:00:05Z',
        ];

        $this->assertTrue(GatewayPayments::isOwnedBy(['metadata' => ['magebit_attempt' => 'mbcko-7-abc']], $attempt));
        // Another attempt's key wins over a matching reference and amount
        $this->assertFalse(GatewayPayments::isOwnedBy(
            ['metadata' => ['magebit_attempt' => 'mbcko-7-old']] + $legacy,
            $attempt
        ));
        $this->assertTrue(GatewayPayments::isOwnedBy($legacy, $attempt));
        $this->assertFalse(GatewayPayments::isOwnedBy(['amount' => 1002] + $legacy, $attempt));
        $this->assertFalse(GatewayPayments::isOwnedBy(['currency' => 'USD'] + $legacy, $attempt));
        $this->assertFalse(GatewayPayments::isOwnedBy(['reference' => '000000101'] + $legacy, $attempt));
        // An older payment that reused the order number
        $this->assertFalse(GatewayPayments::isOwnedBy(['requested_on' => '2025-01-01T09:00:00Z'] + $legacy, $attempt));
        // Within the allowed clock skew
        $this->assertTrue(GatewayPayments::isOwnedBy(['requested_on' => '2025-01-01T09:59:40Z'] + $legacy, $attempt));
    }

    public function testInitialisesTheApiClientWithTheGivenStore(): void
    {
        $this->payments->method('getPaymentDetails')->willReturn(['status' => 'Pending']);
        $this->storeCodes = ['3' => 'portugal'];

        $this->assertSame(['status' => 'Pending'], $this->createGateway()->getDetails('pay_1', 3));
        $this->assertSame(['portugal'], $this->initCodes);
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
        $api->method('init')->willReturnCallback(function ($code) use (&$api) {
            $this->initCodes[] = $code;
            return $api;
        });
        $api->method('getCheckoutApi')->willReturn($checkoutApi);

        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(function ($storeId = null) {
            $store = $this->createMock(StoreInterface::class);
            $store->method('getCode')->willReturn($this->storeCodes[(string)$storeId] ?? 'default');
            return $store;
        });

        return new GatewayPayments($api, $storeManager, $this->createMock(LoggerInterface::class));
    }
}
