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
use Magebit\CheckoutComPayment\ViewModel\MbWay;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CheckoutComMBWayStatusTest extends TestCase
{
    private const NOW = 1700000000;
    private const ORDER_ID = 42;
    private const INCREMENT_ID = '000000042';
    private const QUOTE_ID = 7;
    private const PAYMENT_ID = 'pay_mbway_1';

    private MbWayOrderResolver|MockObject $resolver;
    private AttemptQuoteRestorer|MockObject $restorer;
    private ManagerInterface|MockObject $messages;
    private array $webhooks = [];
    private array $additionalSuccessStates = [];

    protected function setUp(): void
    {
        $this->resolver = $this->createMock(MbWayOrderResolver::class);
        $this->restorer = $this->createMock(AttemptQuoteRestorer::class);
        $this->messages = $this->createMock(ManagerInterface::class);
    }

    public function testDeletedOrderEndsPollingWithoutRestoringACart(): void
    {
        $this->resolver->method('resolve')->willReturn(null);
        $this->restorer->expects($this->never())->method('restore');
        $this->messages->expects($this->once())->method('addErrorMessage');

        $component = $this->poll();

        $this->assertFalse($component->isPolling);
        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_NOT_FOUND, $component->outcome);
        $this->assertSame(['https://shop.test/checkout/cart'], $component->redirects);
    }

    public function testExpiryEventWithoutResponseCodeEndsPolling(): void
    {
        $order = $this->createOrder();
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

    public function testLateDeclineKeepsTheShoppersNewerCart(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->webhooks = [$this->webhook('payment_declined', ['response_code' => '20051'])];
        $this->restorer->method('hasOtherActiveCart')->with(self::QUOTE_ID)->willReturn(true);
        $this->restorer->expects($this->never())->method('restore');
        $this->messages->expects($this->once())->method('addErrorMessage')->with(
            $this->callback(fn ($message) => (string)$message === 'The MB WAY payment for order '
                . self::INCREMENT_ID . ' was not completed, so that order was not paid. Your current cart has been kept.')
        );

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $component->outcome);
        $this->assertSame(['https://shop.test/checkout/cart'], $component->redirects);
    }

    public function testDeclineCodeEndsPolling(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->webhooks = [$this->webhook('payment_declined', ['response_code' => '20051'])];
        $this->messages->expects($this->once())->method('addErrorMessage')->with(
            $this->callback(fn ($message) => (string)$message === 'Your payment was declined. Reason: Declined')
        );

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $this->poll()->outcome);
    }

    public function testApprovalRedirectsToTheSuccessPage(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->webhooks = [$this->webhook('payment_approved', ['response_code' => '10000'])];
        $this->restorer->expects($this->never())->method('restore');

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_SUCCESS, $component->outcome);
        $this->assertSame(['https://shop.test/checkout/onepage/success'], $component->redirects);
    }

    public function testKeepsPollingWhilePendingWithinTheWait(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder(CheckoutComMBWayStatus::MAX_WAIT_SECONDS - 1));
        $this->webhooks = [$this->webhook('payment_pending', [])];
        $this->restorer->expects($this->never())->method('restore');

        $component = $this->poll();

        $this->assertTrue($component->isPolling);
        $this->assertSame([], $component->redirects);
    }

    public function testStopsAfterTheMaximumWaitWithoutRestoringTheCart(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder(CheckoutComMBWayStatus::MAX_WAIT_SECONDS));
        $this->webhooks = [$this->webhook('payment_pending', [])];
        $this->restorer->expects($this->never())->method('restore');
        $this->messages->expects($this->never())->method('addErrorMessage');

        $component = $this->poll();

        $this->assertFalse($component->isPolling);
        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_TIMEOUT, $component->outcome);
        $this->assertSame([], $component->redirects);
    }

    public function testIgnoresEventsOfAnotherReference(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->webhooks = [$this->webhook('payment_declined', ['response_code' => '20051'], '000000999')];

        $this->assertTrue($this->poll()->isPolling);
    }

    public function testIgnoresEventsOfAnotherPaymentWithTheSameOrderNumber(): void
    {
        // Same order number in another store: the gateway stored that payment's webhook under this order
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->webhooks = [
            $this->webhook('payment_declined', ['response_code' => '20051'], self::INCREMENT_ID, 'pay_other'),
            $this->webhook('payment_approved', ['response_code' => '10000'], self::INCREMENT_ID, 'pay_other'),
        ];
        $this->restorer->expects($this->never())->method('restore');

        $component = $this->poll();

        $this->assertTrue($component->isPolling);
        $this->assertSame([], $component->redirects);
    }

    public function testMatchesByReferenceWhenTheOrderHasNoPaymentId(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder(30, null));
        $this->webhooks = [$this->webhook('payment_approved', ['response_code' => '10000'], self::INCREMENT_ID, 'pay_x')];

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_SUCCESS, $this->poll()->outcome);
    }

    public function testExpiryWinsOverAConfiguredPendingSuccessStateInTheSamePoll(): void
    {
        $this->additionalSuccessStates = ['payment_pending'];
        $order = $this->createOrder();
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

    public function testConfiguredPendingSuccessStateCountsWhenNothingDefinitiveArrived(): void
    {
        $this->additionalSuccessStates = ['payment_pending'];
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->webhooks = [$this->webhook('payment_pending', [])];

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_SUCCESS, $this->poll()->outcome);
    }

    public function testCapturedEventWithoutResponseCodeIsASuccess(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->webhooks = [$this->webhook('payment_captured', [])];

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_SUCCESS, $this->poll()->outcome);
    }

    public function testMountBindsThePageToTheSessionOrder(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());

        $component = $this->createComponent();
        $component->mount();

        $this->assertSame($this->bindingFor(self::ORDER_ID), $component->orderBinding);
    }

    public function testAnOldTabStopsWhenTheSessionNowHoldsANewerOrder(): void
    {
        $this->assertStopsWithBinding($this->bindingFor(self::ORDER_ID - 1));
    }

    public function testATamperedBindingStopsPolling(): void
    {
        $this->assertStopsWithBinding(self::ORDER_ID . ':forged');
    }

    public function testAResetBindingStopsPolling(): void
    {
        $this->assertStopsWithBinding('');
    }

    private function assertStopsWithBinding(string $binding): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->webhooks = [$this->webhook('payment_approved', ['response_code' => '10000'])];
        $this->restorer->expects($this->never())->method('restore');
        $this->messages->expects($this->never())->method('addErrorMessage');

        $component = $this->createComponent();
        $component->orderBinding = $binding;
        $component->checkOrderStatus();

        $this->assertFalse($component->isPolling);
        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_NOT_FOUND, $component->outcome);
        $this->assertSame([], $component->redirects);
    }

    public function testNothingToWaitFor(): void
    {
        $this->resolver->method('resolve')->willReturn(null);
        $this->restorer->expects($this->never())->method('restore');

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_NOT_FOUND, $component->outcome);
        $this->assertSame(['https://shop.test/checkout/cart'], $component->redirects);
    }

    private function poll(): CheckoutComMBWayStatus
    {
        $component = $this->createComponent();
        $component->mount();
        $component->checkOrderStatus();

        return $component;
    }

    private function createEncryptor(): EncryptorInterface
    {
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('hash')->willReturnCallback(fn (string $data) => 'sig-' . md5($data));

        return $encryptor;
    }

    private function bindingFor(int $orderId): string
    {
        return $orderId . ':sig-' . md5('checkoutcom-mbway-status|' . $orderId);
    }

    private function createComponent(): CheckoutComMBWayStatus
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
        $config->method('getMbWayAdditionalSuccessStates')->willReturnCallback(fn () => $this->additionalSuccessStates);

        $component = new class(
            new Json(),
            $this->createMock(LoggerInterface::class),
            $this->messages,
            $config,
            $resource,
            $url,
            $this->resolver,
            $this->restorer,
            $this->createClock(),
            $this->createEncryptor()
        ) extends CheckoutComMBWayStatus {
            public array $redirects = [];

            public function redirect($url, $navigate = false)
            {
                $this->redirects[] = $url;
            }
        };

        return $component;
    }

    private function createClock(): DateTime
    {
        $dateTime = $this->createMock(DateTime::class);
        $dateTime->method('gmtTimestamp')->willReturn(self::NOW);

        return $dateTime;
    }

    private function webhook(
        string $type,
        array $data,
        string $reference = self::INCREMENT_ID,
        string $paymentId = self::PAYMENT_ID
    ): array {
        static $id = 0;

        return [
            'id' => ++$id,
            'event_type' => $type,
            'event_data' => json_encode([
                'type' => $type,
                'data' => $data + ['id' => $paymentId, 'reference' => $reference, 'response_summary' => 'Declined'],
            ]),
        ];
    }

    private function createOrder(int $ageSeconds = 30, ?string $paymentId = self::PAYMENT_ID): Order
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getAdditionalInformation')
            ->willReturn($paymentId === null ? [] : ['transaction_info' => ['id' => $paymentId]]);

        $order = $this->createMock(Order::class);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getEntityId')->willReturn(self::ORDER_ID);
        $order->method('getIncrementId')->willReturn(self::INCREMENT_ID);
        $order->method('getQuoteId')->willReturn(self::QUOTE_ID);
        $order->method('getCreatedAt')->willReturn(gmdate('Y-m-d H:i:s', self::NOW - $ageSeconds));

        return $order;
    }
}
