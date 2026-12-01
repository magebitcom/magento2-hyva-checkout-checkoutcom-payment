<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Attempt;

use Magebit\CheckoutComPayment\Model\Attempt\AttemptOrders;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptReconciler;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magebit\CheckoutComPayment\Model\Attempt\FailedAttemptCleaner;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;
use Magebit\CheckoutComPayment\Model\Attempt\StoreScope;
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
    private AttemptOrders|MockObject $attemptOrders;
    private StoreScope|MockObject $storeScope;
    private array $liveOrders = [];

    protected function setUp(): void
    {
        $this->attemptOrders = $this->createMock(AttemptOrders::class);
        $this->attemptOrders->method('findLiveOrders')->willReturnCallback(fn () => $this->liveOrders);
        $this->storeScope = $this->createMock(StoreScope::class);
        $this->storeScope->method('run')->willReturnCallback(fn ($storeId, callable $callable) => $callable());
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
            ['pay_1', 1, ['status' => 'Captured']],
            ['pay_2', 1, ['status' => 'Declined']],
            ['pay_3', 1, ['status' => 'Pending']],
        ]);
        // Only the confirmed unpaid payment is cleaned up (order cancelled and verified, then the cart)
        $this->cleaner->expects($this->once())->method('cleanup')->with(8, null, true)->willReturn('restored');

        $reconciler = $this->createReconciler();

        $this->assertSame(AttemptStore::STATE_COMPLETED, $reconciler->reconcile($paid)['state']);
        $declinedResult = $reconciler->reconcile($declined);
        $this->assertSame(AttemptStore::STATE_FAILED, $declinedResult['state']);
        $this->assertSame('restored', $declinedResult[AttemptReconciler::RESTORE_RESULT]);
        $this->assertSame(AttemptStore::STATE_PLACED, $reconciler->reconcile($pending)['state']);
        // The completed attempt keeps its claim on the quote for good
        $this->assertSame(AttemptStore::STATE_COMPLETED, $this->store->getOpenForQuote(7)['state']);
    }

    public function testADeclinedCaptureLeavesTheAuthorizationAndTheHold(): void
    {
        // payment_capture_declined: the payment stays Authorized; a void with money captured is not unpaid either
        $authorized = $this->store->add(['state' => AttemptStore::STATE_PLACED, 'payment_id' => 'pay_1']);
        $voidedAfterCapture = $this->store->add([
            'state' => AttemptStore::STATE_PLACED,
            'payment_id' => 'pay_2',
            'quote_id' => 8,
        ]);
        $this->gateway->method('getDetails')->willReturnMap([
            ['pay_1', 1, ['status' => 'Authorized']],
            ['pay_2', 1, ['status' => 'Voided', 'balances' => ['total_captured' => 500]]],
        ]);
        $this->cleaner->expects($this->never())->method('cleanup');

        $reconciler = $this->createReconciler();

        $this->assertSame(AttemptStore::STATE_COMPLETED, $reconciler->reconcile($authorized)['state']);
        $this->assertSame(AttemptStore::STATE_COMPLETED, $reconciler->reconcile($voidedAfterCapture)['state']);
        $this->assertNotNull($this->store->getOpenForQuote(7));
        $this->assertNotNull($this->store->getOpenForQuote(8));
    }

    public function testFailedLookupNeverReleases(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_PLACED]);
        $this->gateway->method('getDetails')->willReturn(null);

        $this->assertSame(AttemptStore::STATE_PLACED, $this->createReconciler()->reconcile($attempt)['state']);
    }

    public function testUnknownOutcomeIgnoresPaymentsOfOtherAttemptsAndKeepsTheHold(): void
    {
        $this->store->add(['state' => AttemptStore::STATE_FAILED, 'payment_id' => 'pay_old', 'quote_id' => 7]);
        $attempt = $this->store->add([
            'state' => AttemptStore::STATE_REQUESTED,
            'payment_id' => null,
            'order_id' => 4711,
        ]);
        $this->store->ageSeconds = AttemptReconciler::UNKNOWN_OUTCOME_GRACE_SECONDS;
        $this->gateway->method('findByReference')->with('000000200', 1)
            ->willReturn([['id' => 'pay_old', 'status' => 'Authorized', 'reference' => '000000200']]);
        $this->reversal->expects($this->never())->method('reverse');
        // All returned payments skipped: never a release
        $this->cleaner->expects($this->never())->method('cleanup');
        $this->logger->expects($this->once())->method('critical');

        $this->assertSame(
            AttemptStore::STATE_NEEDS_RECONCILIATION,
            $this->createReconciler()->reconcile($this->store->get($attempt['attempt_id']))['state']
        );
        $this->assertNotNull($this->store->getOpenForQuote(7));
    }

    public function testEmptyLookupKeepsTheHold(): void
    {
        $this->store->ageSeconds = AttemptReconciler::UNKNOWN_OUTCOME_GRACE_SECONDS * 10;
        $attempt = $this->store->add(['state' => AttemptStore::STATE_REQUESTED, 'payment_id' => null]);
        $this->gateway->method('findByReference')->willReturn([]);
        $this->cleaner->expects($this->never())->method('cleanup');

        $reconciler = $this->createReconciler();

        $this->assertSame(AttemptStore::STATE_NEEDS_RECONCILIATION, $reconciler->reconcile($attempt)['state']);
        // Re-checked later: still nothing, still held
        $attempt = $this->store->get($attempt['attempt_id']);
        $this->assertSame(AttemptStore::STATE_NEEDS_RECONCILIATION, $reconciler->reconcile($attempt)['state']);
        $this->assertNotNull($this->store->getOpenForQuote(7));
    }

    public function testAPaymentWithoutTheAttemptKeyMustMatchReferenceAmountCurrencyAndTime(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_REQUESTED, 'payment_id' => null]);
        $this->gateway->method('findByReference')
            ->willReturn([['id' => 'pay_9', 'reference' => '000000200'], ['id' => 'pay_10', 'reference' => '000000200']]);
        $this->gateway->method('getDetails')->willReturnMap([
            // Same reference, other amount: an older payment for the same order number
            ['pay_9', 1, ['status' => 'Captured', 'reference' => '000000200', 'amount' => 999, 'currency' => 'EUR',
                'requested_on' => '2023-11-14T22:13:30Z']],
            // Requested before the attempt started
            ['pay_10', 1, ['status' => 'Captured', 'reference' => '000000200', 'amount' => 1003, 'currency' => 'EUR',
                'requested_on' => '2023-11-14T21:00:00Z']],
        ]);
        $this->reversal->expects($this->never())->method('reverse');

        $this->assertSame(AttemptStore::STATE_REQUESTED, $this->createReconciler()->reconcile($attempt)['state']);
    }

    public function testAPaymentFoundLaterIsReversedFromNeedsReconciliation(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_NEEDS_RECONCILIATION, 'payment_id' => null]);
        $this->gateway->method('findByReference')->willReturn([['id' => 'pay_9', 'reference' => '000000200']]);
        $this->gateway->method('getDetails')->willReturn([
            'status' => 'Captured',
            'reference' => '000000200',
            'amount' => 1003,
            'currency' => 'EUR',
            'requested_on' => '2023-11-14T22:13:30Z',
        ]);
        $this->reversal->expects($this->once())->method('reverse')->with('pay_9', 'Captured', '000000200', 'key-1', 1)
            ->willReturn(['result' => PaymentReversal::RESULT_REQUESTED, 'type' => 'refund', 'action_id' => 'act_9']);
        $this->gateway->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PENDING);

        $this->assertSame(
            AttemptStore::STATE_REVERSAL_PENDING,
            $this->createReconciler()->reconcile($attempt, false)['state']
        );
    }

    public function testUnknownOutcomeWithAPendingPaymentRecordsItAndHolds(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_REQUESTED, 'payment_id' => null]);
        $this->store->ageSeconds = AttemptReconciler::UNKNOWN_OUTCOME_GRACE_SECONDS * 2;
        $this->gateway->method('findByReference')
            ->willReturn([['id' => 'pay_5', 'status' => 'Pending', 'reference' => '000000200']]);
        $this->gateway->method('getDetails')
            ->willReturn(['status' => 'Pending', 'metadata' => ['magebit_attempt' => 'key-1']]);

        $result = $this->createReconciler()->reconcile($attempt);

        $this->assertSame(AttemptStore::STATE_REQUESTED, $result['state']);
        $this->assertSame('pay_5', $result['payment_id']);
    }

    public function testWebhookPaymentIdIsACandidateForAnAttemptWithALostResponse(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_REQUESTED, 'payment_id' => null]);
        $this->gateway->method('findByReference')->willReturn([]);
        $this->gateway->method('getDetails')->with('pay_hook', 1)
            ->willReturn(['status' => 'Declined', 'metadata' => ['magebit_attempt' => 'key-1']]);

        $this->assertSame(
            AttemptStore::STATE_FAILED,
            $this->createReconciler()->reconcile($attempt, false, null, 'pay_hook')['state']
        );
    }

    public function testAcceptedPaymentWithoutOrderIsReversedOnceTaken(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_ACCEPTED]);
        $this->gateway->method('getDetails')->willReturn(['status' => 'Captured']);
        $this->reversal->expects($this->once())->method('reverse')->with('pay_1', 'Captured', '000000200', 'key-1', 1)
            ->willReturn(['result' => PaymentReversal::RESULT_REQUESTED, 'type' => 'refund', 'action_id' => 'act_2']);
        $this->gateway->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PENDING);

        $result = $this->createReconciler()->reconcile($attempt, false);

        $this->assertSame(AttemptStore::STATE_REVERSAL_PENDING, $result['state']);
        $this->assertSame('act_2', $result['reversal_action_id']);
    }

    public function testALiveRequestsLeasePreventsAWebhookReversal(): void
    {
        // The placing request accepted the payment and is saving the order right now
        $attempt = $this->store->add([
            'state' => AttemptStore::STATE_ACCEPTED,
            'owner_token' => 'placing-request',
            'lease_active' => true,
        ]);
        $this->gateway->expects($this->never())->method('getDetails');
        $this->reversal->expects($this->never())->method('reverse');

        $reconciler = $this->createReconciler();

        $this->assertSame(AttemptStore::STATE_ACCEPTED, $reconciler->reconcile($attempt, false)['state']);
        $this->assertSame(AttemptStore::STATE_ACCEPTED, $reconciler->reverse($attempt, 'Captured', false)['state']);
        $this->assertSame([], $this->store->transitions);
    }

    public function testAFailedClaimSendsNoReversal(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_ACCEPTED]);
        // Another request claimed it between this request's read and its claim
        $this->store->rows[$attempt['attempt_id']]['state'] = AttemptStore::STATE_REVERSING;
        $this->reversal->expects($this->never())->method('reverse');

        $this->assertSame(
            AttemptStore::STATE_REVERSING,
            $this->createReconciler()->reverse($attempt, 'Captured', false)['state']
        );
    }

    public function testTheReversalIsClaimedBeforeTheGatewayIsCalled(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_ACCEPTED]);
        $this->reversal->expects($this->once())->method('reverse')->willReturnCallback(function () {
            $this->assertSame(AttemptStore::STATE_REVERSING, $this->store->stateOf());
            return ['result' => PaymentReversal::RESULT_REQUESTED, 'type' => 'void', 'action_id' => 'act_1'];
        });
        $this->gateway->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PENDING);

        $this->createReconciler()->reverse($attempt, 'Authorized', false);
    }

    public function testASavedOrderCarryingThePaymentCompletesTheAttemptInsteadOfReversing(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_ACCEPTED]);
        $this->gateway->method('getDetails')->willReturn(['status' => 'Captured', 'reference' => '000000200']);
        $this->liveOrders = [[
            'entity_id' => 4711,
            'increment_id' => '000000200',
            'quote_id' => 7,
            'state' => 'processing',
            'payment_ids' => ['pay_1'],
        ]];
        $this->reversal->expects($this->never())->method('reverse');

        $result = $this->createReconciler()->reconcile($attempt, false);

        $this->assertSame(AttemptStore::STATE_COMPLETED, $result['state']);
        $this->assertSame(4711, $result['order_id']);
        $this->assertSame(AttemptStore::STATE_COMPLETED, $this->store->getOpenForQuote(7)['state']);
    }

    public function testAnyOtherLiveOrderStopsTheReversalForAManualReconciliation(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_ACCEPTED, 'order_id' => 4711]);
        $this->gateway->method('getDetails')->willReturn(['status' => 'Authorized']);
        // The attempt's own order exists, without the payment: the webhook cannot know whether it is being saved
        $this->liveOrders = [[
            'entity_id' => 4711,
            'increment_id' => '000000200',
            'quote_id' => 7,
            'state' => 'new',
            'payment_ids' => [],
        ]];
        $this->reversal->expects($this->never())->method('reverse');
        $this->logger->expects($this->once())->method('critical');

        $this->assertSame(
            AttemptStore::STATE_NEEDS_RECONCILIATION,
            $this->createReconciler()->reconcile($attempt, false)['state']
        );
        $this->assertNotNull($this->store->getOpenForQuote(7));
    }

    public function testTheOwnersOwnFailedOrderDoesNotStopItsReversal(): void
    {
        $attempt = $this->store->add([
            'state' => AttemptStore::STATE_ACCEPTED,
            'order_id' => 4711,
            'owner_token' => 'placing-request',
            'lease_active' => true,
        ]);
        $this->liveOrders = [[
            'entity_id' => 4711,
            'increment_id' => '000000200',
            'quote_id' => 7,
            'state' => 'new',
            'payment_ids' => [],
        ]];
        $this->reversal->expects($this->once())->method('reverse')
            ->willReturn(['result' => PaymentReversal::RESULT_REQUESTED, 'type' => 'void', 'action_id' => 'act_1']);
        $this->gateway->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PENDING);

        $this->assertSame(
            AttemptStore::STATE_REVERSAL_PENDING,
            $this->createReconciler()->reverse($attempt, 'Authorized', true, 'placing-request')['state']
        );
    }

    public function testUnreconciledAttemptIsReleasedOnceTheGatewayShowsThePaymentGivenBack(): void
    {
        // A void whose response was lost, then a failed refund: the void went through after all
        $attempt = $this->store->add(['state' => AttemptStore::STATE_UNRECONCILED, 'order_id' => 4711]);
        $this->orders->method('get')->willReturn($this->createOrder());
        $this->gateway->method('getDetails')->willReturn(['status' => 'Voided']);
        $this->cleaner->expects($this->once())->method('cleanup')->willReturn('restored');

        $this->assertSame(AttemptStore::STATE_REVERSED, $this->createReconciler()->reconcile($attempt, false)['state']);
    }

    public function testUnreconciledAttemptWithTheMoneyStillTakenStaysHeld(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_UNRECONCILED]);
        $this->gateway->method('getDetails')->willReturn(['status' => 'Captured']);
        $this->cleaner->expects($this->never())->method('cleanup');
        $this->reversal->expects($this->never())->method('reverse');

        $this->assertSame(AttemptStore::STATE_UNRECONCILED, $this->createReconciler()->reconcile($attempt)['state']);
    }

    public function testACrashedCleanupIsRunAgainOnceStale(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_CLEANING, 'reversal_action_id' => 'act_1']);
        $this->cleaner->expects($this->once())->method('cleanup')->willReturn('restored');

        $reconciler = $this->createReconciler();

        // Still fresh: another request may be cleaning up right now
        $this->assertSame(AttemptStore::STATE_CLEANING, $reconciler->reconcile($attempt)['state']);

        $this->store->idleSeconds = AttemptReconciler::STALE_CLAIM_SECONDS;
        $this->assertSame(
            AttemptStore::STATE_REVERSED,
            $reconciler->reconcile($this->store->get($attempt['attempt_id']))['state']
        );
    }

    public function testAStaleReversalIsSentAgainWithTheSameIdempotencyKey(): void
    {
        $this->store->idleSeconds = AttemptReconciler::STALE_CLAIM_SECONDS;
        $attempt = $this->store->add(['state' => AttemptStore::STATE_REVERSING]);
        $this->gateway->method('getDetails')->willReturn(['status' => 'Authorized']);
        $this->reversal->expects($this->once())->method('reverse')->with('pay_1', 'Authorized', '000000200', 'key-1', 1)
            ->willReturn(['result' => PaymentReversal::RESULT_REQUESTED, 'type' => 'void', 'action_id' => 'act_1']);
        $this->gateway->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PENDING);

        $this->assertSame(
            AttemptStore::STATE_REVERSAL_PENDING,
            $this->createReconciler()->reconcile($attempt, false)['state']
        );
    }

    public function testLookupsUseTheAttemptsStoreAndRunInIt(): void
    {
        $attempt = $this->store->add(['state' => AttemptStore::STATE_PLACED, 'store_id' => 3]);
        $this->gateway->expects($this->once())->method('getDetails')->with('pay_1', 3)
            ->willReturn(['status' => 'Pending']);
        $this->storeScope = $this->createMock(StoreScope::class);
        $this->storeScope->expects($this->once())->method('run')->with(3)
            ->willReturnCallback(fn ($storeId, callable $callable) => $callable());

        $this->createReconciler()->reconcile($attempt, false);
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
            $this->attemptOrders,
            $this->storeScope,
            $this->logger,
            1,
            0
        );
    }
}
