<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Quote;

use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
use Magebit\CheckoutComPayment\Test\Unit\Stub\CheckoutSessionStub;
use Magento\Framework\Event\ManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;

class AttemptQuoteRestorerTest extends TestCase
{
    public function testReactivatesOnlyTheGivenInactiveQuote(): void
    {
        $quote = $this->createQuote(7, false);
        $quote->expects($this->once())->method('setIsActive')->with(1)->willReturnSelf();
        $quote->expects($this->once())->method('setReservedOrderId')->with(null)->willReturnSelf();

        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects($this->once())->method('get')->with(7)->willReturn($quote);
        $repository->expects($this->once())->method('save')->with($quote);

        $order = $this->createMock(Order::class);
        $order->method('getQuoteId')->willReturn(7);

        $events = $this->createMock(ManagerInterface::class);
        $events->expects($this->once())->method('dispatch')
            ->with('restore_quote', ['order' => $order, 'quote' => $quote]);

        $session = new CheckoutSessionStub(['last_real_order_id' => '000000042']);
        $restorer = new AttemptQuoteRestorer($repository, $session, $events);

        $this->assertSame(AttemptQuoteRestorer::RESTORED, $restorer->restore(7, $order));
        $this->assertSame($quote, $session->replacedQuote);
        $this->assertArrayNotHasKey('last_real_order_id', $session->values);
        $this->assertSame(0, $session->restoreQuoteCalls);
    }

    public function testLeavesAnActiveQuoteAlone(): void
    {
        $quote = $this->createQuote(7, true);
        $quote->expects($this->never())->method('setIsActive');

        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('get')->willReturn($quote);
        $repository->expects($this->never())->method('save');

        $session = new CheckoutSessionStub();
        $restorer = new AttemptQuoteRestorer($repository, $session, $this->createMock(ManagerInterface::class));

        $this->assertSame(AttemptQuoteRestorer::ALREADY_ACTIVE, $restorer->restore(7));
        $this->assertNull($session->replacedQuote);
    }

    public function testRefusesAQuoteThatIsNotTheOrdersQuote(): void
    {
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects($this->never())->method('get');

        $order = $this->createMock(Order::class);
        $order->method('getQuoteId')->willReturn(8);

        $restorer = new AttemptQuoteRestorer(
            $repository,
            new CheckoutSessionStub(),
            $this->createMock(ManagerInterface::class)
        );

        $this->assertSame(AttemptQuoteRestorer::NOT_FOUND, $restorer->restore(7, $order));
        $this->assertSame(AttemptQuoteRestorer::NOT_FOUND, $restorer->restore(0));
    }

    public function testKeepsAnotherCartWithItemsTheShopperStartedMeanwhile(): void
    {
        $quote = $this->createQuote(7, false);
        $quote->expects($this->never())->method('setIsActive');

        $newCart = $this->createQuote(9, true, 2);
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('get')->with(7)->willReturn($quote);
        $repository->method('getActive')->with(9)->willReturn($newCart);
        $repository->expects($this->never())->method('save');

        $session = new CheckoutSessionStub(['quote_id' => 9]);
        $restorer = new AttemptQuoteRestorer($repository, $session, $this->createMock(ManagerInterface::class));

        $this->assertSame(AttemptQuoteRestorer::KEPT_OTHER_CART, $restorer->restore(7));
        $this->assertNull($session->replacedQuote);
        $this->assertSame(9, $session->values['quote_id']);
    }

    public function testKeepsTheCustomersOtherActiveCartOutsideTheShoppersSession(): void
    {
        $quote = $this->createQuote(7, false, 0, 5);
        $quote->expects($this->never())->method('setIsActive');

        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('get')->willReturn($quote);
        $repository->method('getActiveForCustomer')->with(5)->willReturn($this->createQuote(9, true, 1, 5));
        $repository->expects($this->never())->method('save');

        $restorer = new AttemptQuoteRestorer(
            $repository,
            new CheckoutSessionStub(),
            $this->createMock(ManagerInterface::class)
        );

        $this->assertSame(AttemptQuoteRestorer::KEPT_OTHER_CART, $restorer->restore(7, null, false));
    }

    public function testRestoresWhenTheSessionsOtherCartIsEmptyWithoutAttachingOutsideTheSession(): void
    {
        $quote = $this->createQuote(7, false);
        $quote->method('setIsActive')->willReturnSelf();
        $quote->method('setReservedOrderId')->willReturnSelf();

        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('get')->willReturn($quote);
        $repository->method('getActive')->with(9)->willReturn($this->createQuote(9, true, 0));
        $repository->expects($this->once())->method('save')->with($quote);

        $session = new CheckoutSessionStub(['quote_id' => 9]);
        $restorer = new AttemptQuoteRestorer($repository, $session, $this->createMock(ManagerInterface::class));

        $this->assertSame(AttemptQuoteRestorer::RESTORED, $restorer->restore(7, null, true));
        $this->assertSame($quote, $session->replacedQuote);

        $session = new CheckoutSessionStub(['quote_id' => 9]);
        $quote2 = $this->createQuote(7, false);
        $quote2->method('setIsActive')->willReturnSelf();
        $quote2->method('setReservedOrderId')->willReturnSelf();
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('get')->willReturn($quote2);
        $restorer = new AttemptQuoteRestorer($repository, $session, $this->createMock(ManagerInterface::class));

        $this->assertSame(AttemptQuoteRestorer::RESTORED, $restorer->restore(7, null, false));
        $this->assertNull($session->replacedQuote);
    }

    private function createQuote(int $id, bool $isActive, int $itemsCount = 1, int $customerId = 0): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getIsActive', 'getItemsCount', 'setIsActive', 'setReservedOrderId'])
            ->addMethods(['getCustomerId'])
            ->getMock();
        $quote->method('getId')->willReturn($id);
        $quote->method('getIsActive')->willReturn($isActive);
        $quote->method('getItemsCount')->willReturn($itemsCount);
        $quote->method('getCustomerId')->willReturn($customerId ?: null);

        return $quote;
    }
}
