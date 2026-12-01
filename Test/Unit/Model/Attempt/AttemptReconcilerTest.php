<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Attempt;

use Magebit\CheckoutComPayment\Model\Attempt\AttemptReconciler;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magebit\CheckoutComPayment\Model\Attempt\FailedAttemptCleaner;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;
use Magebit\CheckoutComPayment\Model\Payment\PaymentReversal;
use Magebit\CheckoutComPayment\Test\Unit\Stub\InMemoryAttemptStore;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AttemptReconcilerTest extends TestCase
{
    private InMemoryAttemptStore $store;
    private GatewayPayments|MockObject $gateway;
    private PaymentReversal|MockObject $reversal;
    private FailedAttemptCleaner|MockObject $cleaner;
    private OrderRepositoryInterface|MockObject $orders;
    private LoggerInterface|MockObject $logger;

    protected function setUp(): void
    {
        $this->store = new InMemoryAttemptStore();
        $this->gateway = $this->createMock(GatewayPayments::class);
        $this->reversal = $this->createMock(PaymentReversal::class);
        $this->cleaner = $this->createMock(FailedAttemptCleaner::class);
        $this->orders = $this->createMock(OrderRepositoryInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testVoidedWebhookConfirmsTheReversalThenCleansUpAndReleases(): void
    {
        $attempt = $this->pendingReversal();
        $order = $this->createOrder();
        $this->orders->method('get')->with(4711)->willReturn($order);
        $this->gateway->method('getActionOutcome')->with('pay_1', 'act_1')
            ->willReturn(GatewayPayments::OUTCOME_UNPAID);
        $this->cleaner->expects($this->once())->method('cleanup')->with(7, $order, false)
            ->willReturnCallback(function () {
                // The hold is still in place while the order and cart are being cleaned up
                $this->assertSame(AttemptStore::STATE_CLEANING, $this->store->stateOf());
                return 'restored';
            });

        $result = $this->createReconciler()->reconcile($attempt, false);

        $this->assertSame(AttemptStore::STATE_REVERSED, $result['state']);
        $this->assertSame('restored', $result[AttemptReconciler::RESTORE_RESULT]);
        $this->assertNull($this->store->getOpenForQuote(7));
    }

    public function testOrderAlreadyDeletedByTheGatewayStillReleases(): void
    {
        $attempt = $this->pendingReversal();
        $this->orders->method('get')->willThrowException(new NoSuchEntityException(__('gone')));
        $this->gateway->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PENDING);
        $this->gateway->method('getDetails')->willReturn(['status' => 'Voided']);
        $this->cleaner->expects($this->once())->method('cleanup')->with(7, null, true)->willReturn('restored');

        $this->assertSame(AttemptStore::STATE_REVERSED, $this->createReconciler()->reconcile($attempt)['state']);
    }

    public function testDeclinedReversalKeepsTheHoldAndLogsCritical(): void
    {
        $attempt = $this->pendingReversal();
        $this->gateway->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PAID);
        $this->cleaner->expects($this->never())->method('cleanup');
        $this->logger->expects($this->once())->method('critical');

        $this->assertSame(AttemptStore::STATE_UNRECONCILED, $this->createReconciler()->reconcile($attempt)['state']);
        $this->assertNotNull($this->store->getOpenForQuote(7));
    }

    public function testUnconfirmedReversalStaysPending(): void
    {
        $attempt = $this->pendingReversal();
        $this->gateway->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PENDING);
        $this->gateway->method('getDetails')->willReturn(['status' => 'Authorized']);
        $this->cleaner->expects($this->never())->method('cleanup');

        $this->assertSame(
            AttemptStore::STATE_REVERSAL_PENDING,
            $this->createReconciler()->reconcile($attempt)['state']
        );
    }

    public function testFailingCleanupKeepsBothOnHold(): void
    {
        $attempt = $this->pendingReversal();
        $this->orders->method('get')->willReturn($this->createOrder());
        $this->gateway->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_UNPAID);
        $this->cleaner->method('cleanup')->willThrowException(new \RuntimeException('cannot cancel'));
        $this->logger->expects($this->once())->method('critical');

        $this->assertSame(
            AttemptStore::STATE_CLEANUP_FAILED,
            $this->createReconciler()->reconcile($attempt)['state']
        );
        $this->assertNotNull($this->store->getOpenForQuote(7));
    }

    public function testPlacedPaymentIsSettledByItsStatus(): void
    {
        $paid = $this->store->add(['state' => AttemptStore::STATE_PLACED, 'payment_id' => 'pay_1']);
        $declined = $this->store->add([
            'state' => AttemptStore::STATE_PLACED,
            'payment_id' => 'pay_2',
            'quote_id' => 8,
        ]);
        $pending = $this->store->add([
            'state' => AttemptStore::STATE_PLACED,
            'payment_id' => 'pay_3',
            'quote_id' => 9,
        ]);
        $this->gateway->method('getDetails')->willReturnMap([
            ['pay_1', ['status' => 'Captured']],
            ['pay_2', ['status' => 'Declined']],
            ['pay_3', ['status' => 'Pending']],
        ]);
        $this->cleaner->expects($this->never())->method('cleanup');

        $reconciler = $this->createReconciler();

        $this->assertSame(AttemptStore::STATE_COMPLETED, $reconciler->reconcile($paid)['state']);
        $this->assertSame(AttemptStore::STATE_FAILED, $reconciler->reconcile($declined)['state']);
        $this->assertSame(AttemptStore::STATE_PLACED, $reconciler->reconcile($pending)['state']);
    }

    public function testFailedLookupNeverReleases(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_PLACED]);
        $this->gateway->method('getDetails')->willReturn(null);

        $this->assertSame(AttemptStore::STATE_PLACED, $this->createReconciler()->reconcile($attempt)['state']);
    }

    public function testUnknownOutcomeIgnoresPaymentsOfOtherAttempts(): void
    {
        $this->store->add(['state' => AttemptStore::STATE_FAILED, 'payment_id' => 'pay_old', 'quote_id' => 7]);
        $attempt = $this->store->add([
            'state' => AttemptStore::STATE_REQUESTED,
            'payment_id' => null,
            'order_id' => 4711,
        ]);
        $this->store->ageSeconds = AttemptReconciler::UNKNOWN_OUTCOME_GRACE_SECONDS;
        $this->gateway->method('findByReference')->with('000000200')
            ->willReturn([['id' => 'pay_old', 'status' => 'Authorized', 'reference' => '000000200']]);
        $this->reversal->expects($this->never())->method('reverse');
        $this->orders->method('get')->willReturn($this->createOrder());
        // Order-first order of this attempt: cancelled before the cart is given back
        $this->cleaner->expects($this->once())->method('cleanup')->willReturn('restored');

        $this->assertSame(
            AttemptStore::STATE_FAILED,
            $this->createReconciler()->reconcile($this->store->get($attempt['attempt_id']))['state']
        );
    }

    public function testUnknownOutcomeWithAPendingPaymentRecordsItAndHolds(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_REQUESTED, 'payment_id' => null]);
        $this->store->ageSeconds = AttemptReconciler::UNKNOWN_OUTCOME_GRACE_SECONDS * 2;
        $this->gateway->method('findByReference')
            ->willReturn([['id' => 'pay_5', 'status' => 'Pending', 'reference' => '000000200']]);

        $result = $this->createReconciler()->reconcile($attempt);

        $this->assertSame(AttemptStore::STATE_REQUESTED, $result['state']);
        $this->assertSame('pay_5', $result['payment_id']);
    }

    public function testAcceptedPaymentWithoutOrderIsReversedOnceTaken(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_ACCEPTED]);
        $this->gateway->method('getDetails')->willReturn(['status' => 'Captured']);
        $this->reversal->expects($this->once())->method('reverse')->with('pay_1', 'Captured', '000000200', 'key-1')
            ->willReturn(['result' => PaymentReversal::RESULT_REQUESTED, 'type' => 'refund', 'action_id' => 'act_2']);
        $this->gateway->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PENDING);

        $result = $this->createReconciler()->reconcile($attempt, false);

        $this->assertSame(AttemptStore::STATE_REVERSAL_PENDING, $result['state']);
        $this->assertSame('act_2', $result['reversal_action_id']);
    }

    public function testUnreconciledAttemptsAreLeftForTheMerchant(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_UNRECONCILED]);
        $this->gateway->expects($this->never())->method('getDetails');

        $this->assertSame(AttemptStore::STATE_UNRECONCILED, $this->createReconciler()->reconcile($attempt)['state']);
    }

    private function pendingReversal(): array
    {
        return $this->store->add([
            'state' => AttemptStore::STATE_REVERSAL_PENDING,
            'reversal_action_id' => 'act_1',
            'order_id' => 4711,
            'method' => 'checkoutcom_card_payment',
            'source' => null,
        ]);
    }

    private function createOrder(): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getQuoteId')->willReturn(7);

        return $order;
    }

    private function createReconciler(): AttemptReconciler
    {
        return new AttemptReconciler(
            $this->store,
            $this->gateway,
            $this->reversal,
            $this->cleaner,
            $this->orders,
            $this->logger,
            1,
            0
        );
    }
}
