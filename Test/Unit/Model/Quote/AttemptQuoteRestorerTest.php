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
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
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
        $restorer = new AttemptQuoteRestorer($repository, $session, $events, $this->createMock(ResourceConnection::class));

        $this->assertTrue($restorer->restore(7, $order));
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
        $restorer = new AttemptQuoteRestorer($repository, $session, $this->createMock(ManagerInterface::class), $this->createMock(ResourceConnection::class));

        $this->assertFalse($restorer->restore(7));
        $this->assertNull($session->replacedQuote);
    }

    public function testKeepsANewerCartOfTheSession(): void
    {
        $quote = $this->createQuote(7, false);
        $quote->expects($this->never())->method('setIsActive');
        $newerCart = $this->createQuote(9, true);
        $newerCart->method('getItemsCount')->willReturn(2);

        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('get')->willReturnCallback(fn (int $id) => $id === 9 ? $newerCart : $quote);
        $repository->expects($this->never())->method('save');

        $session = new CheckoutSessionStub(['quote_id' => 9]);
        $restorer = new AttemptQuoteRestorer($repository, $session, $this->createMock(ManagerInterface::class), $this->createMock(ResourceConnection::class));

        $this->assertTrue($restorer->hasOtherActiveCart(7));
        $this->assertFalse($restorer->restore(7));
        $this->assertNull($session->replacedQuote);
        $this->assertSame(9, $session->values['quote_id']);
    }

    public function testReplacesAnEmptyOrInactiveSessionCart(): void
    {
        $emptyCart = $this->createQuote(9, true);
        $emptyCart->method('getItemsCount')->willReturn(0);
        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->method('get')->willReturn($emptyCart);

        $restorer = new AttemptQuoteRestorer(
            $repository,
            new CheckoutSessionStub(['quote_id' => 9]),
            $this->createMock(ManagerInterface::class),
            $this->createMock(ResourceConnection::class)
        );

        $this->assertFalse($restorer->hasOtherActiveCart(7));
        $this->assertFalse($restorer->hasOtherActiveCart(9));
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
            $this->createMock(ManagerInterface::class),
            $this->createMock(ResourceConnection::class)
        );

        $this->assertFalse($restorer->restore(7, $order));
        $this->assertFalse($restorer->restore(0));
    }

    public function testReleaseDetachesTheSessionCartAndWritesTheFlagToTheDatabase(): void
    {
        $quote = $this->createQuote(7, true);
        $quote->expects($this->once())->method('setIsActive')->with(false)->willReturnSelf();

        $repository = $this->createMock(CartRepositoryInterface::class);
        $repository->expects($this->never())->method('save');

        $session = new CheckoutSessionStub(['quote_id' => 7]);
        $restorer = new AttemptQuoteRestorer(
            $repository,
            $session,
            $this->createMock(ManagerInterface::class),
            $this->expectDeactivation(7)
        );

        $restorer->release($quote);

        $this->assertSame(1, $session->clearQuoteCalls);
        $this->assertNull($session->values['quote_id']);
    }

    public function testReleaseWritesTheFlagEvenWhenTheQuoteAlreadyReadsInactive(): void
    {
        // Magento sets is_active = 0 on the object before saving; if that save failed the row is still active
        $quote = $this->createQuote(7, false);
        $quote->expects($this->once())->method('setIsActive')->with(false)->willReturnSelf();

        $session = new CheckoutSessionStub(['quote_id' => 7]);
        $restorer = new AttemptQuoteRestorer(
            $this->createMock(CartRepositoryInterface::class),
            $session,
            $this->createMock(ManagerInterface::class),
            $this->expectDeactivation(7)
        );

        $restorer->release($quote);

        $this->assertSame(1, $session->clearQuoteCalls);
    }

    public function testReleaseLeavesAnotherSessionCartAttached(): void
    {
        $quote = $this->createQuote(7, true);

        $session = new CheckoutSessionStub(['quote_id' => 9]);
        $restorer = new AttemptQuoteRestorer(
            $this->createMock(CartRepositoryInterface::class),
            $session,
            $this->createMock(ManagerInterface::class),
            $this->expectDeactivation(7)
        );

        $restorer->release($quote);

        $this->assertSame(0, $session->clearQuoteCalls);
        $this->assertSame(9, $session->values['quote_id']);
    }

    public function testReleasePassesADatabaseFailureOnWithoutTouchingTheSession(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('update')->willThrowException(new \RuntimeException('db down'));
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $session = new CheckoutSessionStub(['quote_id' => 7]);
        $restorer = new AttemptQuoteRestorer(
            $this->createMock(CartRepositoryInterface::class),
            $session,
            $this->createMock(ManagerInterface::class),
            $resource
        );

        try {
            $restorer->release($this->createQuote(7, true));
            $this->fail('The database failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }

        $this->assertSame(0, $session->clearQuoteCalls);
    }

    public function testReleaseWritesTheFlagBeforeASessionFailure(): void
    {
        $session = new CheckoutSessionStub(['quote_id' => 7]);
        $session->clearQuoteFailure = new \RuntimeException('event observer failed');
        $restorer = new AttemptQuoteRestorer(
            $this->createMock(CartRepositoryInterface::class),
            $session,
            $this->createMock(ManagerInterface::class),
            $this->expectDeactivation(7)
        );

        $this->expectException(\RuntimeException::class);
        $restorer->release($this->createQuote(7, true));
    }

    private function expectDeactivation(int $quoteId): ResourceConnection
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())->method('update')
            ->with('quote', ['is_active' => 0], ['entity_id = ?' => $quoteId])
            ->willReturn(1);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return $resource;
    }

    private function createQuote(int $id, bool $isActive): Quote
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn($id);
        $quote->method('getIsActive')->willReturn($isActive);

        return $quote;
    }
}
