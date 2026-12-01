<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Attempt;

use Magebit\CheckoutComPayment\Model\Attempt\AttemptMaintenance;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptOrders;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptReconciler;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;
use Magebit\CheckoutComPayment\Test\Unit\Stub\InMemoryAttemptStore;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AttemptMaintenanceTest extends TestCase
{
    private InMemoryAttemptStore $store;
    private AttemptReconciler|MockObject $reconciler;
    private GatewayPayments|MockObject $gateway;
    private AttemptOrders|MockObject $orders;

    protected function setUp(): void
    {
        $this->store = new InMemoryAttemptStore();
        $this->reconciler = $this->createMock(AttemptReconciler::class);
        $this->gateway = $this->createMock(GatewayPayments::class);
        $this->orders = $this->createMock(AttemptOrders::class);
        $this->orders->method('findLiveOrders')->willReturn([]);
    }

    public function testReconcilesIdleHoldsOutsideAnyLeaseAndBacksOff(): void
    {
        $this->store->idleSeconds = AttemptMaintenance::MIN_IDLE_SECONDS;
        $held = $this->store->add(['state' => AttemptStore::STATE_UNRECONCILED]);
        $settled = $this->store->add(['state' => AttemptStore::STATE_PLACED, 'quote_id' => 8]);
        $this->store->add(['state' => AttemptStore::STATE_ACCEPTED, 'quote_id' => 9, 'owner_token' => 'live',
            'lease_active' => true]);
        $this->store->add(['state' => AttemptStore::STATE_COMPLETED, 'quote_id' => 10]);

        $this->reconciler->expects($this->exactly(2))->method('reconcile')->willReturnCallback(
            function (array $attempt, bool $inShopperSession) use ($settled) {
                $this->assertFalse($inShopperSession);

                if ($attempt['attempt_id'] === $settled['attempt_id']) {
                    $this->store->transition($attempt['attempt_id'], [AttemptStore::STATE_PLACED], AttemptStore::STATE_COMPLETED);
                }

                return $this->store->get($attempt['attempt_id']);
            }
        );

        $result = $this->createMaintenance()->reconcileDue(10);

        $this->assertSame([AttemptStore::STATE_UNRECONCILED => 1, AttemptStore::STATE_COMPLETED => 1], $result);
        $this->assertSame(1, $this->store->rows[$held['attempt_id']]['check_count']);
        $this->assertSame(AttemptMaintenance::BASE_BACKOFF_SECONDS, $this->store->rows[$held['attempt_id']]['next_check_in']);
        $this->assertSame(0, $this->store->rows[$settled['attempt_id']]['check_count']);
    }

    public function testNothingIsDueBeforeTheIdleTime(): void
    {
        $this->store->add(['state' => AttemptStore::STATE_REQUESTED]);
        $this->reconciler->expects($this->never())->method('reconcile');

        $this->assertSame([], $this->createMaintenance()->reconcileDue());
    }

    public function testBackoffGrowsAndIsCapped(): void
    {
        $this->assertSame(600, AttemptMaintenance::getBackoffSeconds(0));
        $this->assertSame(1200, AttemptMaintenance::getBackoffSeconds(1));
        $this->assertSame(AttemptMaintenance::MAX_BACKOFF_SECONDS, AttemptMaintenance::getBackoffSeconds(50));
    }

    public function testReleaseIsRefusedWhileAPaymentOfTheAttemptIsTaken(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_NEEDS_RECONCILIATION, 'payment_id' => null]);
        $this->reconciler->method('reconcile')->willReturnArgument(0);
        $this->gateway->method('findByReference')->willReturn([['id' => 'pay_9', 'reference' => '000000200']]);
        $this->gateway->method('getDetails')->willReturn(['status' => 'Captured']);
        $this->reconciler->expects($this->never())->method('release');

        $result = $this->createMaintenance()->release($attempt['attempt_id']);

        $this->assertFalse($result['released']);
        $this->assertStringContainsString('Payment pay_9 is Captured', $result['reason']);
    }

    public function testReleaseIsRefusedWhenTheLookupFails(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_NEEDS_RECONCILIATION, 'payment_id' => null]);
        $this->reconciler->method('reconcile')->willReturnArgument(0);
        $this->gateway->method('findByReference')->willReturn(null);
        $this->reconciler->expects($this->never())->method('release');

        $this->assertFalse($this->createMaintenance()->release($attempt['attempt_id'])['released']);
    }

    public function testReleaseIsRefusedForAnAttemptTheGatewayStillSettles(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_REVERSAL_PENDING]);
        $this->reconciler->method('reconcile')->willReturnArgument(0);
        $this->reconciler->expects($this->never())->method('release');

        $this->assertFalse($this->createMaintenance()->release($attempt['attempt_id'])['released']);
    }

    public function testReleaseAfterVerifiedNoPaymentTaken(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_NEEDS_RECONCILIATION, 'payment_id' => null]);
        $this->reconciler->method('reconcile')->willReturnArgument(0);
        $this->gateway->method('findByReference')->willReturn([['id' => 'pay_9', 'reference' => '000000200']]);
        $this->gateway->method('getDetails')->willReturn(['status' => 'Declined']);
        $this->reconciler->expects($this->once())->method('release')->willReturnCallback(function (array $attempt) {
            $this->store->transition($attempt['attempt_id'], [$attempt['state']], AttemptStore::STATE_FAILED);
            return $this->store->get($attempt['attempt_id']);
        });

        $result = $this->createMaintenance()->release($attempt['attempt_id']);

        $this->assertTrue($result['released']);
        $this->assertNull($this->store->getOpenForQuote(7));
    }

    private function createMaintenance(): AttemptMaintenance
    {
        return new AttemptMaintenance(
            $this->store,
            $this->reconciler,
            $this->gateway,
            $this->orders,
            $this->createMock(LoggerInterface::class)
        );
    }
}
