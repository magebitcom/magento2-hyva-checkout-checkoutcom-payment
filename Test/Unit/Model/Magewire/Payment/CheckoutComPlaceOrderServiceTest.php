<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Magewire\Payment;

use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Methods\CardPaymentMethod;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use CheckoutCom\Magento2\Model\Service\MethodHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderStatusHandlerService;
use CheckoutCom\Magento2\Model\Service\PaymentErrorHandlerService;
use CheckoutCom\Magento2\Model\Service\QuoteHandlerService;
use Hyva\Checkout\Model\Magewire\Payment\AbstractOrderData;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComApm;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComCard;
use Magebit\CheckoutComPayment\Model\Apm\ApmDataValidator;
use Magebit\CheckoutComPayment\Model\Magewire\Payment\CheckoutComPlaceOrderService;
use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
use Magebit\CheckoutComPayment\Test\Unit\Stub\CheckoutSessionStub;
use Magebit\CheckoutComPayment\ViewModel\MbWay;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment as QuotePayment;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CheckoutComPlaceOrderServiceTest extends TestCase
{
    private const QUOTE_ID = 7;
    private const STORE_ID = 1;
    private const RESERVED_ID = '000000100';
    private const ORDER_ENTITY_ID = 4711;
    private const VALID = ['http_metadata' => 'valid'];

    private CheckoutSessionStub $session;
    private Config|MockObject $config;
    private QuoteHandlerService|MockObject $quoteHandler;
    private OrderHandlerService|MockObject $orderHandler;
    private OrderStatusHandlerService|MockObject $orderStatusHandler;
    private CardPaymentMethod|MockObject $gatewayMethod;
    private OrderRepositoryInterface|MockObject $orderRepository;
    private AttemptQuoteRestorer|MockObject $quoteRestorer;
    private LoggerInterface|MockObject $psrLogger;
    private Utilities|MockObject $utilities;

    protected function setUp(): void
    {
        $this->session = new CheckoutSessionStub([
            CheckoutComCard::PAYMENT_TOKEN => 'tok_123',
            'last_real_order_id' => '000000001',
            'last_order_id' => 1,
            'last_quote_id' => 1,
        ]);

        $this->config = $this->createMock(Config::class);
        $this->quoteHandler = $this->createMock(QuoteHandlerService::class);
        $this->quoteHandler->method('isQuote')->willReturn(true);
        $this->quoteHandler->method('getReference')->willReturn(self::RESERVED_ID);

        $this->orderHandler = $this->createMock(OrderHandlerService::class);
        $this->orderHandler->method('setMethodId')->willReturnSelf();
        $this->orderHandler->method('isOrder')->willReturnCallback(
            fn ($order) => $order instanceof Order && $order->getId() > 0
        );
        $this->orderHandler->method('getOrder')->willReturn($this->createMock(Order::class));

        $this->orderStatusHandler = $this->createMock(OrderStatusHandlerService::class);
        $this->gatewayMethod = $this->createMock(CardPaymentMethod::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->quoteRestorer = $this->createMock(AttemptQuoteRestorer::class);
        $this->psrLogger = $this->createMock(LoggerInterface::class);
        $this->utilities = $this->createMock(Utilities::class);
        $this->utilities->method('setPaymentData')->willReturnArgument(0);
    }

    public function testReturnsTheRealOrderIdOfAnAcceptedPayment(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn($this->accepted());
        $order = $this->createOrder();
        $this->orderHandler->expects($this->once())->method('handleOrder')->willReturn($order);
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $service = $this->createService();

        $this->assertSame(self::ORDER_ENTITY_ID, $service->placeOrder($this->createQuote()));
        $this->assertSame('checkout/onepage/success', $service->getRedirectUrl($this->createQuote()));
    }

    public function testDeclineInPaymentFirstModeNeverRestoresAnotherOrdersCart(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')
            ->willReturn(self::VALID + ['status' => 'Declined', 'response_summary' => 'Insufficient Funds']);
        $this->orderHandler->expects($this->never())->method('handleOrder');
        $this->quoteRestorer->expects($this->never())->method('restore');
        $this->orderStatusHandler->expects($this->never())->method('handleFailedPayment');

        $this->assertRefused('Your payment was declined. Reason: Insufficient Funds');
        $this->assertSame(0, $this->session->restoreQuoteCalls);
    }

    public function testDeclineInOrderFirstModeRestoresOnlyTheAttemptsOrderOnce(): void
    {
        $this->useOrderFirst();
        $order = $this->createOrder();
        $this->orderHandler->method('handleOrder')->willReturn($order);
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn(self::VALID + ['status' => 'Declined']);

        $this->quoteRestorer->expects($this->once())->method('restore')->with(self::QUOTE_ID, $order);
        $this->orderStatusHandler->expects($this->once())->method('handleFailedPayment')->with($order);

        $this->assertRefused('Your payment was declined.');
        $this->assertSame(0, $this->session->restoreQuoteCalls);
    }

    public function testFailingCleanupStillRefusesAndDoesNotRunTwice(): void
    {
        $this->useOrderFirst();
        $order = $this->createOrder();
        $this->orderHandler->method('handleOrder')->willReturn($order);
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn(self::VALID + ['status' => 'Declined']);

        $this->quoteRestorer->expects($this->once())->method('restore');
        $this->orderStatusHandler->expects($this->once())->method('handleFailedPayment')
            ->willThrowException(new \RuntimeException('cancel failed'));
        $this->psrLogger->expects($this->once())->method('critical')
            ->with('Checkout.com: failed payment could not be cleaned up');

        $this->assertRefused('Your payment was declined.');
    }

    public function testKeepsTheOrderOfAnAcceptedPaymentWhenItCannotBeSaved(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn($this->accepted());
        $order = $this->createOrder();
        $this->orderHandler->method('handleOrder')->willReturn($order);
        $this->orderRepository->method('save')->willThrowException(new CouldNotSaveException(__('db down')));

        $this->quoteRestorer->expects($this->never())->method('restore');
        $this->orderHandler->expects($this->never())->method('deleteOrder');
        $this->orderStatusHandler->expects($this->never())->method('handleFailedPayment');
        $this->psrLogger->expects($this->once())->method('critical')->with(
            $this->stringContains('Reconcile the payment with the order manually'),
            $this->callback(fn (array $context) => $context['payment_id'] === 'pay_1'
                && $context['quote_id'] === self::QUOTE_ID
                && $context['reference'] === self::RESERVED_ID
                && $context['order_increment'] === '000000200')
        );

        $this->assertRefused(
            'We could not complete your order, but your payment may have been taken. Please do not pay'
            . ' again; contact us and quote reference ' . self::RESERVED_ID . '.'
        );
    }

    public function testKeepsTheOrderOfAnAcceptedPaymentInOrderFirstMode(): void
    {
        $this->useOrderFirst();
        $order = $this->createOrder();
        $this->orderHandler->method('handleOrder')->willReturn($order);
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn($this->accepted('Captured'));
        $this->utilities = $this->createMock(Utilities::class);
        $this->utilities->method('setPaymentData')->willThrowException(new \RuntimeException('broken'));

        $this->quoteRestorer->expects($this->never())->method('restore');
        $this->orderStatusHandler->expects($this->never())->method('handleFailedPayment');
        $this->psrLogger->expects($this->once())->method('critical');

        $this->assertRefused(
            'We could not complete your order, but your payment may have been taken. Please do not pay'
            . ' again; contact us and quote reference 000000200.'
        );
    }

    public function testRefusesAnIncompleteMbWayPayloadBeforeReservingAnOrder(): void
    {
        $this->useOrderFirst();
        $this->session->values[CheckoutComApm::SELECTED_APM] = 'mbway';
        $this->session->values[CheckoutComApm::APM_DATA] = ['mbway' => ['country_code' => '351', 'number' => '9x']];

        $this->quoteHandler->expects($this->never())->method('getReference');
        $this->orderHandler->expects($this->never())->method('handleOrder');
        $this->gatewayMethod->expects($this->never())->method('sendPaymentRequest');

        $this->assertRefused(
            'Please enter a valid country code and phone number using digits only.',
            'checkoutcom_apm'
        );

        $this->session->values[CheckoutComApm::APM_DATA] = ['mbway' => ['country_code' => '351']];
        $this->assertRefused('Please complete all required fields for MB WAY payment.', 'checkoutcom_apm');
    }

    public function testSendsAValidMbWayPayloadAndWaitsOnTheStatusPage(): void
    {
        $this->usePaymentFirst();
        $this->session->values[CheckoutComApm::SELECTED_APM] = 'mbway';
        $this->session->values[CheckoutComApm::APM_DATA] = [
            'mbway' => ['country_code' => '351', 'number' => '912345678', 'source' => 'evil'],
        ];
        $this->gatewayMethod->expects($this->once())->method('sendPaymentRequest')
            ->with([
                'methodId' => 'checkoutcom_apm',
                'source' => 'mbway',
                'country_code' => '351',
                'number' => '912345678',
            ])
            ->willReturn($this->accepted('Pending'));
        $this->orderHandler->method('handleOrder')->willReturn($this->createOrder());

        $service = $this->createService();

        $this->assertSame(self::ORDER_ENTITY_ID, $service->placeOrder($this->createQuote('checkoutcom_apm')));
        $this->assertSame('checkout_com/onepage/status', $service->getRedirectUrl($this->createQuote()));
    }

    public function testRefusesAnUnknownMethodAndAMissingToken(): void
    {
        $this->orderHandler->expects($this->never())->method('handleOrder');

        $this->assertRefused('The selected payment method is not available.', 'free');

        unset($this->session->values[CheckoutComCard::PAYMENT_TOKEN]);
        $this->assertRefused('Please enter valid card details.');
    }

    private function assertRefused(string $message, string $method = 'checkoutcom_card_payment'): void
    {
        $service = $this->createService();

        try {
            $service->placeOrder($this->createQuote($method));
            $this->fail('The order was placed');
        } catch (LocalizedException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($message, $service->getErrorMessage());
        }
    }

    private function usePaymentFirst(): void
    {
        $this->config->method('isPaymentWithPaymentFirst')->willReturn(true);
        $this->config->method('isPaymentWithOrderFirst')->willReturn(false);
    }

    private function useOrderFirst(): void
    {
        $this->config->method('isPaymentWithPaymentFirst')->willReturn(false);
        $this->config->method('isPaymentWithOrderFirst')->willReturn(true);
    }

    private function accepted(string $status = 'Authorized'): array
    {
        return self::VALID + ['id' => 'pay_1', 'status' => $status];
    }

    private function createService(): CheckoutComPlaceOrderService
    {
        $methodHandler = $this->createMock(MethodHandlerService::class);
        $methodHandler->method('get')->willReturn($this->gatewayMethod);

        $api = $this->createMock(ApiHandlerService::class);
        $api->method('init')->willReturnSelf();
        $api->method('isValidResponse')->willReturnCallback(
            fn (array $response) => ($response['http_metadata'] ?? null) === 'valid'
        );

        $store = $this->createMock(StoreInterface::class);
        $store->method('getCode')->willReturn('default');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new CheckoutComPlaceOrderService(
            storeManager: $storeManager,
            scopeConfig: $this->createMock(ScopeConfigInterface::class),
            quoteHandler: $this->quoteHandler,
            orderHandler: $this->orderHandler,
            orderStatusHandler: $this->orderStatusHandler,
            methodHandler: $methodHandler,
            apiHandler: $api,
            paymentErrorHandler: $this->createMock(PaymentErrorHandlerService::class),
            utilities: $this->utilities,
            logger: $this->createMock(Logger::class),
            psrLogger: $this->psrLogger,
            session: $this->session,
            orderRepository: $this->orderRepository,
            json: new Json(),
            config: $this->config,
            cartManagement: $this->createMock(CartManagementInterface::class),
            quoteRestorer: $this->quoteRestorer,
            apmDataValidator: new ApmDataValidator($this->createMock(MbWay::class)),
            orderData: $this->createMock(AbstractOrderData::class)
        );
    }

    private function createQuote(string $method = 'checkoutcom_card_payment'): Quote
    {
        $methodInstance = $this->createMock(MethodInterface::class);
        $methodInstance->method('getCode')->willReturn($method);

        $payment = $this->createMock(QuotePayment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getMethodInstance')->willReturn($methodInstance);

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getStoreId', 'getPayment', 'getReservedOrderId'])
            ->addMethods(['getGrandTotal', 'getQuoteCurrencyCode'])
            ->getMock();
        $quote->method('getId')->willReturn(self::QUOTE_ID);
        $quote->method('getStoreId')->willReturn(self::STORE_ID);
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getReservedOrderId')->willReturn(self::RESERVED_ID);
        $quote->method('getGrandTotal')->willReturn(10.0);
        $quote->method('getQuoteCurrencyCode')->willReturn('EUR');

        return $quote;
    }

    private function createOrder(): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(self::ORDER_ENTITY_ID);
        $order->method('getEntityId')->willReturn(self::ORDER_ENTITY_ID);
        $order->method('getIncrementId')->willReturn('000000200');
        $order->method('getQuoteId')->willReturn(self::QUOTE_ID);
        $order->method('getGrandTotal')->willReturn(10.0);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');

        return $order;
    }
}
