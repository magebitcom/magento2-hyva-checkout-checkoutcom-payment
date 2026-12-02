<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Order;

use Magebit\CheckoutComPayment\Model\Order\MbWayOrderResolver;
use Magebit\CheckoutComPayment\Test\Unit\Stub\CheckoutSessionStub;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class MbWayOrderResolverTest extends TestCase
{
    private const ORDER_ID = 42;
    private const QUOTE_ID = 7;
    private const STORE_ID = 2;

    public function testResolvesTheSessionsMbWayOrderByEntityId(): void
    {
        $order = $this->createOrder();
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->expects($this->once())->method('get')->with(self::ORDER_ID)->willReturn($order);

        $this->assertSame($order, $this->createResolver($repository)->resolve());
    }

    public function testNoLastOrderInTheSession(): void
    {
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->expects($this->never())->method('get');

        $this->assertNull($this->createResolver($repository, ['last_quote_id' => self::QUOTE_ID])->resolve());
    }

    public function testDeletedOrder(): void
    {
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->willThrowException(new NoSuchEntityException(__('gone')));

        $this->assertNull($this->createResolver($repository)->resolve());
    }

    public function testOrderOfAnotherStore(): void
    {
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->willReturn($this->createOrder(storeId: 1));

        $this->assertNull($this->createResolver($repository)->resolve());
    }

    public function testOrderOfAnotherQuote(): void
    {
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->willReturn($this->createOrder(quoteId: 8));

        $this->assertNull($this->createResolver($repository)->resolve());
    }

    public function testOrderPaidWithAnotherMethod(): void
    {
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->willReturn($this->createOrder(method: 'checkoutcom_card_payment'));

        $this->assertNull($this->createResolver($repository)->resolve());
    }

    public function testOrderPaidWithAnotherAlternativePaymentMethod(): void
    {
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->willReturn($this->createOrder(source: 'sepa'));

        $this->assertNull($this->createResolver($repository)->resolve());
    }

    private function createResolver(
        OrderRepositoryInterface $repository,
        array $session = ['last_order_id' => self::ORDER_ID, 'last_quote_id' => self::QUOTE_ID]
    ): MbWayOrderResolver {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(self::STORE_ID);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        return new MbWayOrderResolver(new CheckoutSessionStub($session), $repository, $storeManager);
    }

    private function createOrder(
        int $storeId = self::STORE_ID,
        int $quoteId = self::QUOTE_ID,
        string $method = 'checkoutcom_apm',
        string $source = 'mbway'
    ): Order {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getAdditionalInformation')->willReturn(['method_id' => $source]);

        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(self::ORDER_ID);
        $order->method('getStoreId')->willReturn($storeId);
        $order->method('getQuoteId')->willReturn($quoteId);
        $order->method('getPayment')->willReturn($payment);

        return $order;
    }
}
