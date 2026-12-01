<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Attempt;

use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderStatusHandlerService;
use Magebit\CheckoutComPayment\Model\Attempt\FailedAttemptCleaner;
use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FailedAttemptCleanerTest extends TestCase
{
    private string $state = 'new';
    private bool $deleted = false;
    private array $calls = [];
    private OrderStatusHandlerService|MockObject $statusHandler;
    private OrderManagementInterface|MockObject $management;
    private AttemptQuoteRestorer|MockObject $restorer;

    protected function setUp(): void
    {
        $this->statusHandler = $this->createMock(OrderStatusHandlerService::class);
        $this->management = $this->createMock(OrderManagementInterface::class);
        $this->restorer = $this->createMock(AttemptQuoteRestorer::class);
        $this->restorer->method('restore')->willReturnCallback(function () {
            $this->calls[] = 'restore';
            return AttemptQuoteRestorer::RESTORED;
        });
    }

    public function testTheCartIsGivenBackOnlyAfterTheOrderIsVerifiedCancelled(): void
    {
        $this->statusHandler->method('handleFailedPayment')->willReturnCallback(function () {
            $this->calls[] = 'cancel';
            $this->state = Order::STATE_CANCELED;
        });

        $this->assertSame(AttemptQuoteRestorer::RESTORED, $this->createCleaner()->cleanup(7, $this->createOrder()));
        $this->assertSame(['cancel', 'restore'], $this->calls);
    }

    public function testAnOrderTheGatewayLeftOpenIsCancelledBeforeTheCartIsGivenBack(): void
    {
        // "Order action on failed payment" = "Do nothing"
        $this->management->expects($this->once())->method('cancel')->with(4711)->willReturnCallback(function () {
            $this->calls[] = 'cancel';
            $this->state = Order::STATE_CANCELED;
            return true;
        });

        $this->createCleaner()->cleanup(7, $this->createOrder());
        $this->assertSame(['cancel', 'restore'], $this->calls);
    }

    public function testAnOrderThatStaysOpenKeepsTheCartClosed(): void
    {
        $this->management->method('cancel')->willReturn(false);
        $this->restorer->expects($this->never())->method('restore');
        $this->expectException(LocalizedException::class);

        $this->createCleaner()->cleanup(7, $this->createOrder());
    }

    public function testARepeatedCleanupLeavesACancelledOrderAlone(): void
    {
        $this->state = Order::STATE_CANCELED;
        $this->statusHandler->expects($this->never())->method('handleFailedPayment');
        $this->management->expects($this->never())->method('cancel');

        $this->createCleaner()->cleanup(7, $this->createOrder());
        $this->assertSame(['restore'], $this->calls);
    }

    public function testADeletedPaymentFirstOrderCounts(): void
    {
        $orderHandler = $this->createMock(OrderHandlerService::class);
        $orderHandler->expects($this->once())->method('deleteOrder')->willReturnCallback(function () {
            $this->deleted = true;
        });

        $this->createCleaner(false, $orderHandler)->cleanup(7, $this->createOrder());
        $this->assertSame(['restore'], $this->calls);
    }

    private function createCleaner(bool $orderFirst = true, ?OrderHandlerService $orderHandler = null): FailedAttemptCleaner
    {
        $config = $this->createMock(Config::class);
        $config->method('isPaymentWithOrderFirst')->willReturn($orderFirst);

        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('get')->with(4711)->willReturnCallback(function () {
            if ($this->deleted) {
                throw new NoSuchEntityException(__('gone'));
            }

            return $this->createOrder();
        });

        return new FailedAttemptCleaner(
            $config,
            $orderHandler ?? $this->createMock(OrderHandlerService::class),
            $this->statusHandler,
            $this->restorer,
            $repository,
            $this->management
        );
    }

    private function createOrder(): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(4711);
        $order->method('getQuoteId')->willReturn(7);
        $order->method('getState')->willReturnCallback(fn () => $this->state);

        return $order;
    }
}
