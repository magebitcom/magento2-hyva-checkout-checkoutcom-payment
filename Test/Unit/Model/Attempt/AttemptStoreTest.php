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
        $this->connection->method('quoteInto')->willReturnCallback(
            fn (string $text, $value) => str_replace('?', "'" . $value . "'", $text)
        );

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->with('checkout')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $this->store = new AttemptStore($resource);
    }

    public function testStartClaimsTheQuoteForItsOwnerBeforeAnythingIsReserved(): void
    {
        $this->connection->expects($this->once())->method('insert')->with(
            AttemptStore::TABLE,
            $this->callback(fn (array $row) => $row['quote_id'] === 7
                && $row['active_quote_id'] === 7
                && $row['state'] === AttemptStore::STATE_REQUESTED
                && $row['reference'] === ''
                && $row['owner_token'] === 'owner-1'
                && (string)$row['lease_expires_at'] === 'DATE_ADD(CURRENT_TIMESTAMP, INTERVAL '
                    . AttemptStore::LEASE_SECONDS . ' SECOND)'
                && preg_match('/\Ambcko-7-[0-9a-f]{24}\z/', $row['idempotency_key']) === 1
                && strlen($row['idempotency_key'] . '-refund') <= 64)
        );
        $this->connection->method('lastInsertId')->willReturn('3');
        $this->connection->method('fetchRow')->willReturn(['attempt_id' => 3, 'state' => 'requested']);

        $this->assertSame(3, $this->store->start(7, 1, 'checkoutcom_card_payment', null, 'owner-1')['attempt_id']);
    }

    public function testASecondAttemptForAHeldOrCompletedQuoteIsRefused(): void
    {
        $this->connection->method('insert')->willThrowException(new DuplicateException('active_quote_id'));
        $this->expectException(AttemptInProgressException::class);

        $this->store->start(7, 1, 'checkoutcom_card_payment', null, 'owner-1');
    }

    public function testReleasingTransitionClearsTheHoldOnlyFromTheExpectedStateAndWithoutAnotherOwner(): void
    {
        $this->connection->expects($this->once())->method('update')->with(
            AttemptStore::TABLE,
            $this->callback(fn (array $values) => $values['payment_id'] === 'pay_1'
                && $values['state'] === AttemptStore::STATE_FAILED
                && $values['active_quote_id'] === null
                && (string)$values['version'] === 'version + 1'
                && !isset($values['quote_id'])),
            $this->callback(fn (array $where) => $where['attempt_id = ?'] === 3
                && $where['state IN (?)'] === [AttemptStore::STATE_REQUESTED]
                && in_array(
                    '(owner_token IS NULL OR lease_expires_at IS NULL OR lease_expires_at <= CURRENT_TIMESTAMP)',
                    $where,
                    true
                ))
        )->willReturn(0);

        $this->assertFalse($this->store->transition(
            3,
            [AttemptStore::STATE_REQUESTED],
            AttemptStore::STATE_FAILED,
            ['payment_id' => 'pay_1', 'quote_id' => 99]
        ));
    }

    public function testTheOwnerMayChangeItsLeasedAttempt(): void
    {
        $this->connection->expects($this->once())->method('update')->with(
            AttemptStore::TABLE,
            $this->anything(),
            $this->callback(fn (array $where) => in_array(
                "(owner_token IS NULL OR lease_expires_at IS NULL OR lease_expires_at <= CURRENT_TIMESTAMP"
                . " OR owner_token = 'owner-1')",
                $where,
                true
            ))
        )->willReturn(1);

        $this->assertTrue($this->store->transition(
            3,
            [AttemptStore::STATE_REQUESTED],
            AttemptStore::STATE_ACCEPTED,
            [],
            'owner-1'
        ));
    }

    public function testCompletedKeepsTheClaimAndHoldingStatesKeepTheHold(): void
    {
        $this->connection->expects($this->exactly(2))->method('update')->with(
            AttemptStore::TABLE,
            $this->callback(fn (array $values) => !array_key_exists('active_quote_id', $values)),
            $this->anything()
        )->willReturn(1);

        $this->assertTrue($this->store->transition(
            3,
            [AttemptStore::STATE_ACCEPTED],
            AttemptStore::STATE_REVERSAL_PENDING,
            ['reversal_action_id' => 'act_1']
        ));
        $this->assertTrue($this->store->transition(3, [AttemptStore::STATE_PLACED], AttemptStore::STATE_COMPLETED));
    }

    public function testAStaleClaimIsOnlyTakenAfterItsIdleTime(): void
    {
        $this->connection->expects($this->once())->method('update')->with(
            AttemptStore::TABLE,
            $this->anything(),
            $this->callback(
                fn (array $where) => ($where['updated_at <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? SECOND)'] ?? null)
                    === 300
            )
        )->willReturn(1);

        $this->assertTrue($this->store->transition(
            3,
            [AttemptStore::STATE_CLEANING],
            AttemptStore::STATE_CLEANING,
            [],
            null,
            300
        ));
    }

    public function testLeaseRenewalNeedsTheOwnerAndTheExpectedState(): void
    {
        $this->connection->expects($this->once())->method('update')->with(
            AttemptStore::TABLE,
            $this->anything(),
            [
                'attempt_id = ?' => 3,
                'owner_token = ?' => 'owner-1',
                'state IN (?)' => [AttemptStore::STATE_ACCEPTED],
            ]
        )->willReturn(0);

        $this->assertFalse($this->store->renewLease(3, 'owner-1', [AttemptStore::STATE_ACCEPTED]));
    }

    public function testLeaseOfAnotherRequestIsDetected(): void
    {
        $leased = ['lease_active' => '1', 'owner_token' => 'owner-1'];

        $this->assertTrue(AttemptStore::isLeasedByOther($leased, null));
        $this->assertTrue(AttemptStore::isLeasedByOther($leased, 'owner-2'));
        $this->assertFalse(AttemptStore::isLeasedByOther($leased, 'owner-1'));
        $this->assertFalse(AttemptStore::isLeasedByOther(['lease_active' => '0', 'owner_token' => 'x'], null));
    }
}
