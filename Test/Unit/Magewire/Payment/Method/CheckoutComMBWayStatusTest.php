<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Magewire\Payment\Method;

use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComMBWayStatus;
use Magebit\CheckoutComPayment\Model\Order\MbWayOrderResolver;
use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
use Magebit\CheckoutComPayment\Model\Session\PaymentAttempt;
use Magebit\CheckoutComPayment\Test\Unit\Stub\CheckoutSessionStub;
use Magebit\CheckoutComPayment\ViewModel\MbWay;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CheckoutComMBWayStatusTest extends TestCase
{
    private const NOW = 1700000000;
    private const ORDER_ID = 42;
    private const INCREMENT_ID = '000000042';
    private const QUOTE_ID = 7;

    private CheckoutSessionStub $session;
    private MbWayOrderResolver|MockObject $resolver;
    private AttemptQuoteRestorer|MockObject $restorer;
    private ManagerInterface|MockObject $messages;
    private array $webhooks = [];

    protected function setUp(): void
    {
        $this->session = new CheckoutSessionStub(['last_order_id' => self::ORDER_ID]);
        $this->resolver = $this->createMock(MbWayOrderResolver::class);
        $this->restorer = $this->createMock(AttemptQuoteRestorer::class);
        $this->messages = $this->createMock(ManagerInterface::class);
    }

    public function testDeletedOrderEndsPollingAsAFailureAndRestoresItsCart(): void
    {
        $this->recordAttempt(self::NOW - 30);
        $this->resolver->method('resolve')->willReturn(null);
        $this->restorer->expects($this->once())->method('restore')->with(self::QUOTE_ID, null);
        $this->messages->expects($this->once())->method('addErrorMessage');

        $component = $this->poll();

        $this->assertFalse($component->isPolling);
        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $component->outcome);
        $this->assertSame(['https://shop.test/hyva_checkout/index'], $component->redirects);
        $this->assertArrayNotHasKey(PaymentAttempt::SESSION_KEY, $this->session->values);
    }

    public function testExpiryEventWithoutResponseCodeEndsPolling(): void
    {
        $order = $this->createOrder();
        $this->recordAttempt(self::NOW - 30);
        $this->resolver->method('resolve')->willReturn($order);
        $this->webhooks = [
            $this->webhook('payment_pending', []),
            $this->webhook('payment_expired', []),
        ];
        $this->restorer->expects($this->once())->method('restore')->with(self::QUOTE_ID, $order);

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $component->outcome);
        $this->assertSame(['https://shop.test/hyva_checkout/index'], $component->redirects);
    }

    public function testDeclineCodeEndsPolling(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt(self::NOW - 30);
        $this->webhooks = [$this->webhook('payment_declined', ['response_code' => '20051'])];
        $this->messages->expects($this->once())->method('addErrorMessage')->with(
            $this->callback(fn ($message) => (string)$message === 'Your payment was declined. Reason: Declined')
        );

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $this->poll()->outcome);
    }

    public function testApprovalRedirectsToTheSuccessPage(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt(self::NOW - 30);
        $this->webhooks = [$this->webhook('payment_approved', ['response_code' => '10000'])];
        $this->restorer->expects($this->never())->method('restore');

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_SUCCESS, $component->outcome);
        $this->assertSame(['https://shop.test/checkout/onepage/success'], $component->redirects);
    }

    public function testKeepsPollingWhilePendingWithinTheWait(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt(self::NOW - 60);
        $this->webhooks = [$this->webhook('payment_pending', [])];
        $this->restorer->expects($this->never())->method('restore');

        $component = $this->poll();

        $this->assertTrue($component->isPolling);
        $this->assertSame([], $component->redirects);
    }

    public function testStopsAfterTheMaximumWait(): void
    {
        $order = $this->createOrder();
        $this->resolver->method('resolve')->willReturn($order);
        $this->recordAttempt(self::NOW - CheckoutComMBWayStatus::MAX_WAIT_SECONDS);
        $this->restorer->expects($this->once())->method('restore')->with(self::QUOTE_ID, $order);

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_TIMEOUT, $component->outcome);
        $this->assertSame(['https://shop.test/checkout/cart'], $component->redirects);
    }

    public function testIgnoresEventsOfAnotherReference(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt(self::NOW - 30);
        $this->webhooks = [$this->webhook('payment_declined', ['response_code' => '20051'], '000000999')];

        $this->assertTrue($this->poll()->isPolling);
    }

    public function testNothingToWaitFor(): void
    {
        $this->resolver->method('resolve')->willReturn(null);
        $this->restorer->expects($this->never())->method('restore');

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_NOT_FOUND, $component->outcome);
        $this->assertSame(['https://shop.test/checkout/cart'], $component->redirects);
    }

    public function testAttemptOfAnotherOrderIsNotUsed(): void
    {
        $this->recordAttempt(self::NOW - 30);
        $this->session->values['last_order_id'] = 43;
        $this->resolver->method('resolve')->willReturn(null);
        $this->restorer->expects($this->never())->method('restore');

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_NOT_FOUND, $this->poll()->outcome);
    }

    private function poll(): CheckoutComMBWayStatus
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->with('order_id = ?', self::ORDER_ID)->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturnCallback(fn () => $this->webhooks);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $url = $this->createMock(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(fn ($path) => 'https://shop.test/' . $path);

        $config = $this->createMock(MbWay::class);
        $config->method('getMbWayAdditionalSuccessStates')->willReturn([]);

        $component = new class(
            new Json(),
            $this->createMock(LoggerInterface::class),
            $this->messages,
            $config,
            $resource,
            $url,
            $this->resolver,
            $this->restorer,
            $this->createPaymentAttempt()
        ) extends CheckoutComMBWayStatus {
            public array $redirects = [];

            public function redirect($url, $navigate = false)
            {
                $this->redirects[] = $url;
            }
        };

        $component->checkOrderStatus();

        return $component;
    }

    private function createPaymentAttempt(): PaymentAttempt
    {
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new PaymentAttempt($this->session, $dateTime, $storeManager);
    }

    private function recordAttempt(int $startedAt): void
    {
        $this->session->values[PaymentAttempt::SESSION_KEY] = [
            'state' => PaymentAttempt::STATE_PLACED,
            'quote_id' => self::QUOTE_ID,
            'store_id' => 1,
            'reference' => self::INCREMENT_ID,
            'payment_id' => 'pay_1',
            'method' => 'checkoutcom_apm',
            'source' => 'mbway',
            'order_id' => self::ORDER_ID,
            'increment_id' => self::INCREMENT_ID,
            'started_at' => $startedAt,
        ];
    }

    private function webhook(string $type, array $data, string $reference = self::INCREMENT_ID): array
    {
        static $id = 0;

        return [
            'id' => ++$id,
            'event_type' => $type,
            'event_data' => json_encode([
                'type' => $type,
                'data' => $data + ['reference' => $reference, 'response_summary' => 'Declined'],
            ]),
        ];
    }

    private function createOrder(): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(self::ORDER_ID);
        $order->method('getIncrementId')->willReturn(self::INCREMENT_ID);
        $order->method('getQuoteId')->willReturn(self::QUOTE_ID);
        $order->method('getCreatedAt')->willReturn('2023-11-14 22:00:00');

        return $order;
    }
}
