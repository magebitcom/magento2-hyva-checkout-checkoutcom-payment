<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Attempt;

use Magebit\CheckoutComPayment\Model\Attempt\AttemptInProgressException;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AttemptStoreTest extends TestCase
{
    private Mysql|MockObject $connection;
    private AttemptStore $store;

    protected function setUp(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $select->method('limit')->willReturnSelf();

        $this->connection = $this->createMock(Mysql::class);
        $this->connection->method('select')->willReturn($select);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->with('checkout')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->store = new AttemptStore($resource);
    }

    public function testStartPutsTheQuoteOnHoldWithAnAttemptKey(): void
    {
        $this->connection->expects($this->once())->method('insert')->with(
            AttemptStore::TABLE,
            $this->callback(fn (array $row) => $row['quote_id'] === 7
                && $row['active_quote_id'] === 7
                && $row['state'] === AttemptStore::STATE_REQUESTED
                && $row['reference'] === '000000100'
                && $row['order_id'] === 4711
                && preg_match('/\Ambcko-7-[0-9a-f]{8}-[0-9a-f]{16}\z/', $row['idempotency_key']) === 1
                && strlen($row['idempotency_key'] . '-refund') <= 64)
        );
        $this->connection->method('lastInsertId')->willReturn('3');
        $this->connection->method('fetchRow')->willReturn(['attempt_id' => 3, 'state' => 'requested']);

        $this->assertSame(
            3,
            $this->store->start(7, 1, '000000100', 'checkoutcom_card_payment', null, 4711, '000000100')['attempt_id']
        );
    }

    public function testASecondAttemptForAHeldQuoteIsRefused(): void
    {
        $this->connection->method('insert')->willThrowException(new DuplicateException('active_quote_id'));
        $this->expectException(AttemptInProgressException::class);

        $this->store->start(7, 1, '000000100', 'checkoutcom_card_payment', null);
    }

    public function testReleasingTransitionClearsTheHoldOnlyFromTheExpectedState(): void
    {
        $this->connection->expects($this->once())->method('update')->with(
            AttemptStore::TABLE,
            ['payment_id' => 'pay_1', 'state' => AttemptStore::STATE_FAILED, 'active_quote_id' => null],
            ['attempt_id = ?' => 3, 'state IN (?)' => [AttemptStore::STATE_REQUESTED]]
        )->willReturn(0);

        $this->assertFalse($this->store->transition(
            3,
            [AttemptStore::STATE_REQUESTED],
            AttemptStore::STATE_FAILED,
            ['payment_id' => 'pay_1', 'quote_id' => 99]
        ));
    }

    public function testHoldingTransitionKeepsTheHold(): void
    {
        $this->connection->expects($this->once())->method('update')->with(
            AttemptStore::TABLE,
            ['reversal_action_id' => 'act_1', 'state' => AttemptStore::STATE_REVERSAL_PENDING],
            $this->anything()
        )->willReturn(1);

        $this->assertTrue($this->store->transition(
            3,
            [AttemptStore::STATE_ACCEPTED],
            AttemptStore::STATE_REVERSAL_PENDING,
            ['reversal_action_id' => 'act_1']
        ));
    }
}
