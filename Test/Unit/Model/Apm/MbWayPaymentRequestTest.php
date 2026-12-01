<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Apm;

use Checkout\CheckoutApiException;
use Checkout\Common\CustomerRequest;
use Checkout\HttpMetadata;
use Checkout\JsonSerializer;
use Checkout\Payments\PaymentsClient;
use Checkout\Payments\Request\PaymentRequest;
use Checkout\Payments\ShippingDetails;
use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use CheckoutCom\Magento2\Model\Service\QuoteHandlerService;
use Magebit\CheckoutComPayment\Model\Apm\MbWayPaymentRequest;
use Magebit\CheckoutComPayment\Model\Payment\GatewayAmount;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class MbWayPaymentRequestTest extends TestCase
{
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

        $customer = new CustomerRequest();
        $customer->email = 'shopper@example.com';
        $customer->name = 'Ana Silva';

        $this->api = $this->createMock(ApiHandlerService::class);
        $this->api->method('init')->with('default', 'store')->willReturnSelf();
        $this->api->method('getCheckoutApi')->willReturn($checkoutApi);
        $this->api->method('getBaseMetadata')->willReturn(['udf5' => '{"server_url":"https://shop.test/"}']);
        $this->api->method('createCustomer')->willReturn($customer);
        $this->api->method('createShippingAddress')->willReturn(new ShippingDetails());
        $this->api->method('createItems')->willReturn([]);
    }

    public function testSendsTheMbWayRequestWithTheAttemptsIdempotencyKey(): void
    {
        $quote = $this->createMock(Quote::class);
        $sent = null;

        $this->payments->expects($this->once())->method('requestPayment')
            ->with($this->isInstanceOf(PaymentRequest::class), 'mbcko-7-key')
            ->willReturnCallback(function (PaymentRequest $request) use (&$sent) {
                $sent = $request;
                return ['id' => 'pay_1', 'status' => 'Pending'];
            });

        $response = $this->createRequest()->send(
            $quote,
            ['methodId' => 'checkoutcom_apm', 'source' => 'mbway', 'country_code' => '351', 'number' => '912345678'],
            10.03,
            'EUR',
            '000000100',
            'mbcko-7-key'
        );

        $this->assertSame(['id' => 'pay_1', 'status' => 'Pending'], $response);

        $body = json_decode((new JsonSerializer())->serialize($sent), true);
        $this->assertSame(['type' => 'mbway'], $body['source']);
        // Integer minor units: 10.03 * 100 is 1002.9999999999999 in floating point
        $this->assertSame(1003, $body['amount']);
        $this->assertSame('EUR', $body['currency']);
        $this->assertSame('000000100', $body['reference']);
        $this->assertFalse($body['capture']);
        $this->assertSame(
            ['email' => 'shopper@example.com', 'name' => 'Ana Silva', 'phone' => [
                'country_code' => '351',
                'number' => '912345678',
            ]],
            $body['customer']
        );
        $this->assertSame('https://shop.test/checkout_com/payment/verify', $body['success_url']);
        $this->assertSame('https://shop.test/checkout_com/payment/fail', $body['failure_url']);
        $this->assertSame('checkoutcom_apm', $body['metadata']['methodId']);
        $this->assertSame('{"server_url":"https://shop.test/"}', $body['metadata']['udf5']);
        $this->assertSame('mbcko-7-key', $body['metadata'][MbWayPaymentRequest::ATTEMPT_METADATA_KEY]);
        $this->assertSame('Regular', $body['payment_type']);
        $this->assertSame('pc_1', $body['processing_channel_id']);
        $this->assertSame('Payment request from Shop', $body['description']);
    }

    public function testAnUnknownOutcomeIsResentOnceWithTheSameIdempotencyKey(): void
    {
        $bodies = [];
        $this->payments->expects($this->exactly(2))->method('requestPayment')
            ->with($this->isInstanceOf(PaymentRequest::class), 'mbcko-7-key')
            ->willReturnCallback(function (PaymentRequest $request) use (&$bodies) {
                $bodies[] = (new JsonSerializer())->serialize($request);

                if (count($bodies) === 1) {
                    throw $this->apiException(504);
                }

                return ['id' => 'pay_1', 'status' => 'Pending'];
            });

        $this->assertSame(['id' => 'pay_1', 'status' => 'Pending'], $this->send());
        // The same logical charge
        $this->assertSame($bodies[0], $bodies[1]);
    }

    public function testARefusedRequestIsNotResent(): void
    {
        $this->payments->expects($this->once())->method('requestPayment')->willThrowException($this->apiException(422));
        $this->expectException(CheckoutApiException::class);

        $this->send();
    }

    public function testRefusesAnotherCurrencyBeforeSending(): void
    {
        $this->payments->expects($this->never())->method('requestPayment');
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('MB WAY is only available for payments in euro.');

        $this->createRequest()->send(
            $this->createMock(Quote::class),
            ['country_code' => '351', 'number' => '912345678'],
            12.5,
            'USD',
            '000000100',
            'key'
        );
    }

    private function send(): array
    {
        return $this->createRequest()->send(
            $this->createMock(Quote::class),
            ['country_code' => '351', 'number' => '912345678'],
            10.03,
            'EUR',
            '000000100',
            'mbcko-7-key'
        );
    }

    private function apiException(int $status): CheckoutApiException
    {
        $exception = new CheckoutApiException('status ' . $status);
        $exception->http_metadata = new HttpMetadata('', $status, [], '1.1');

        return $exception;
    }

    private function createRequest(): MbWayPaymentRequest
    {
        $config = $this->createMock(Config::class);
        $config->method('needsAutoCapture')->willReturn(false);
        $config->method('getStoreUrl')->willReturn('https://shop.test/');
        $config->method('getStoreName')->willReturn('Shop');
        $config->method('getValue')->with('channel_id')->willReturn('pc_1');

        // As the gateway converts: a float, e.g. 1002.9999999999999 for 10.03
        $quoteHandler = $this->createMock(QuoteHandlerService::class);
        $quoteHandler->method('amountToGateway')->willReturnCallback(fn (float $amount) => $amount * 100);

        $utilities = $this->createMock(Utilities::class);
        $utilities->method('formatDecimals')->willReturnCallback(fn ($amount) => round($amount * 100) / 100);
        $utilities->method('objectToArray')->willReturn([]);

        $store = $this->createMock(StoreInterface::class);
        $store->method('getCode')->willReturn('default');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new MbWayPaymentRequest(
            $this->api,
            new GatewayAmount($quoteHandler, $utilities),
            $config,
            $utilities,
            $storeManager,
            $this->createMock(Logger::class)
        );
    }
}
