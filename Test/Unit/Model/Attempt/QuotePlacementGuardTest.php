<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Attempt;

use Magebit\CheckoutComPayment\Model\Attempt\QuotePlacementGuard;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\CartLockedException;
use Magento\Quote\Model\CartMutexInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;

class QuotePlacementGuardTest extends TestCase
{
    private array $quoteRow = [
        'is_active' => '1',
        'grand_total' => '10.0300',
        'quote_currency_code' => 'EUR',
        'reserved_order_id' => null,
    ];
    private bool $hasOrder = false;
    private array $locked = [];

    public function testRunsThePlacementInsideTheCartLockOfTheQuote(): void
    {
        $result = $this->createGuard()->run($this->createQuote(), function () {
            $this->assertSame([7], $this->locked);
            return 4711;
        });

        $this->assertSame(4711, $result);
    }

    public function testASecondRequestForTheSameCartIsRefusedWithoutPlacing(): void
    {
        $mutex = $this->createMock(CartMutexInterface::class);
        $mutex->method('execute')->willThrowException(new CartLockedException(__('locked')));

        $this->assertRefusedWith(
            'Your order is already being placed. Please wait a moment and do not pay again.',
            $mutex
        );
    }

    public function testAQuoteNoLongerActiveIsRefused(): void
    {
        // e.g. the first request submitted it while this one waited with a stale copy
        $this->quoteRow['is_active'] = '0';

        $this->assertRefusedWith(
            'This cart has already been ordered or is no longer available. Please check your orders before paying'
            . ' again.'
        );
    }

    public function testAChangedTotalOrReservationIsRefused(): void
    {
        $this->quoteRow['grand_total'] = '12.0000';
        $this->assertRefusedWith('Your cart was updated in the meantime. Please review your order total and try again.');

        $this->quoteRow['grand_total'] = '10.0300';
        $this->quoteRow['reserved_order_id'] = '000000200';
        $this->assertRefusedWith(
            'Your cart was updated in the meantime. Please review your order total and try again.',
            null,
            '000000199'
        );
    }

    public function testAQuoteWithALiveOrderIsRefused(): void
    {
        $this->hasOrder = true;

        $this->assertRefusedWith('This cart has already been ordered. Please check your orders before paying again.');
    }

    private function assertRefusedWith(
        string $message,
        ?CartMutexInterface $mutex = null,
        ?string $reservedHere = null
    ): void {
        try {
            $this->createGuard($mutex)->run($this->createQuote($reservedHere), function () {
                $this->fail('The placement ran');
            });
            $this->fail('Not refused');
        } catch (LocalizedException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    private function createGuard(?CartMutexInterface $mutex = null): QuotePlacementGuard
    {
        if ($mutex === null) {
            $mutex = $this->createMock(CartMutexInterface::class);
            $mutex->method('execute')->willReturnCallback(function (int $id, callable $callable) {
                $this->locked[] = $id;
                return $callable();
            });
        }

        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('limit')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchRow')->willReturnCallback(fn () => $this->quoteRow);
        $connection->method('fetchOne')->willReturnCallback(fn () => $this->hasOrder ? '4711' : false);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new QuotePlacementGuard($mutex, $resource);
    }

    private function createQuote(?string $reservedOrderId = null): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getReservedOrderId'])
            ->addMethods(['getGrandTotal', 'getQuoteCurrencyCode'])
            ->getMock();
        $quote->method('getId')->willReturn(7);
        $quote->method('getReservedOrderId')->willReturn($reservedOrderId);
        $quote->method('getGrandTotal')->willReturn(10.03);
        $quote->method('getQuoteCurrencyCode')->willReturn('EUR');

        return $quote;
    }
}
