<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Magewire\Payment\Method;

use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComMBWayStatus;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptReconciler;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;
use Magebit\CheckoutComPayment\Model\Order\MbWayOrderResolver;
use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
use Magebit\CheckoutComPayment\Model\Session\PaymentAttempt;
use Magebit\CheckoutComPayment\Test\Unit\Stub\CheckoutSessionStub;
use Magebit\CheckoutComPayment\Test\Unit\Stub\InMemoryAttemptStore;
use Magebit\CheckoutComPayment\ViewModel\MbWay;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CheckoutComMBWayStatusTest extends TestCase
{
    private const ORDER_ID = 42;
    private const INCREMENT_ID = '000000042';
    private const QUOTE_ID = 7;
    private const PAYMENT_ID = 'pay_1';

    private CheckoutSessionStub $session;
    private InMemoryAttemptStore $store;
    private MbWayOrderResolver|MockObject $resolver;
    private AttemptReconciler|MockObject $reconciler;
    private GatewayPayments|MockObject $gatewayPayments;
    private ManagerInterface|MockObject $messages;
    private array $webhooks = [];

    protected function setUp(): void
    {
        $this->session = new CheckoutSessionStub(['last_order_id' => self::ORDER_ID]);
        $this->store = new InMemoryAttemptStore();
        $this->resolver = $this->createMock(MbWayOrderResolver::class);
        $this->reconciler = $this->createMock(AttemptReconciler::class);
        $this->gatewayPayments = $this->createMock(GatewayPayments::class);
        $this->messages = $this->createMock(ManagerInterface::class);
    }

    public function testDeletedOrderIsConfirmedUnpaidAtTheGatewayBeforeTheCartIsRestored(): void
    {
        $this->recordAttempt();
        $this->resolver->method('resolve')->willReturn(null);
        $this->reconcilerSettles(AttemptStore::STATE_FAILED, AttemptQuoteRestorer::RESTORED);
        $this->messages->expects($this->once())->method('addErrorMessage');

        $component = $this->poll();

        $this->assertFalse($component->isPolling);
        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $component->outcome);
        $this->assertSame(['https://shop.test/hyva_checkout/index'], $component->redirects);
        $this->assertArrayNotHasKey(PaymentAttempt::SESSION_KEY, $this->session->values);
        $this->assertSame(AttemptStore::STATE_FAILED, $this->store->stateOf());
    }

    public function testDeletedOrderWithAnUnknownOutcomeKeepsPolling(): void
    {
        $this->recordAttempt();
        $this->resolver->method('resolve')->willReturn(null);
        $this->reconciler->method('reconcile')->willReturnArgument(0);

        $this->assertTrue($this->poll()->isPolling);
    }

    public function testATerminalEventIsOnlyATriggerForTheGatewayLookup(): void
    {
        $order = $this->createOrder();
        $this->recordAttempt();
        $this->resolver->method('resolve')->willReturn($order);
        $this->webhooks = [
            $this->webhook('payment_pending', [], '2025-01-01T10:00:00Z'),
            $this->webhook('payment_expired', [], '2025-01-01T10:05:00Z'),
        ];
        $this->reconcilerSettles(AttemptStore::STATE_FAILED, AttemptQuoteRestorer::RESTORED);

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $component->outcome);
        $this->assertSame(['https://shop.test/hyva_checkout/index'], $component->redirects);
        $this->assertNull($this->store->getOpenForQuote(self::QUOTE_ID));
    }

    public function testAStoredCaptureDeclinedEventNeverReleasesWhileTheAuthorizationStands(): void
    {
        // The webhook row may be stored before the gateway processed it; the payment is still Authorized
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt();
        $this->webhooks = [$this->webhook('payment_capture_declined', ['response_code' => '20051'])];
        $this->reconciler->expects($this->once())->method('reconcile')->willReturnArgument(0);
        $this->messages->expects($this->never())->method('addErrorMessage');

        $component = $this->poll();

        $this->assertTrue($component->isPolling);
        $this->assertSame([], $component->redirects);
        $this->assertSame(AttemptStore::STATE_PLACED, $this->store->stateOf());
        $this->assertSame(1, $this->session->values[PaymentAttempt::SESSION_KEY]);
    }

    public function testDeclineCodeEndsPollingOnceTheGatewayConfirmsIt(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt();
        $this->webhooks = [$this->webhook('payment_declined', ['response_code' => '20051'])];
        $this->reconcilerSettles(AttemptStore::STATE_FAILED, AttemptQuoteRestorer::RESTORED);
        $this->messages->expects($this->once())->method('addErrorMessage')->with(
            $this->callback(fn ($message) => (string)$message === 'Your payment was declined. Reason: Declined')
        );

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $this->poll()->outcome);
    }

    public function testTheCartIsReportedRestoredOnlyWhenThisRequestDidTheCleanup(): void
    {
        // The webhook path claimed and cleaned up first: this page restores nothing itself
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt();
        $this->webhooks = [$this->webhook('payment_declined', ['response_code' => '20051'])];
        $this->reconcilerSettles(AttemptStore::STATE_FAILED, null);

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $component->outcome);
        $this->assertSame(['https://shop.test/checkout/cart'], $component->redirects);
    }

    public function testAnAttemptHeldForReconciliationStopsWithAnError(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt();
        $this->webhooks = [$this->webhook('payment_declined', ['response_code' => '20051'])];
        $this->reconcilerSettles(AttemptStore::STATE_CLEANUP_FAILED, null);

        $component = $this->poll();

        $this->assertFalse($component->isPolling);
        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_ERROR, $component->outcome);
        $this->assertSame([], $component->redirects);
    }

    public function testApprovalRedirectsToTheSuccessPageOnceTheGatewayConfirmsIt(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt();
        $this->webhooks = [$this->webhook('payment_approved', ['response_code' => '10000'])];
        $this->reconcilerSettles(AttemptStore::STATE_COMPLETED, null);

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_SUCCESS, $component->outcome);
        $this->assertSame(['https://shop.test/checkout/onepage/success'], $component->redirects);
        $this->assertSame(AttemptStore::STATE_COMPLETED, $this->store->stateOf());
    }

    public function testApprovalFollowedByAVoidIsResolvedByTheGateway(): void
    {
        $order = $this->createOrder();
        $this->resolver->method('resolve')->willReturn($order);
        $this->recordAttempt();
        // Stored out of order: the void happened after the approval
        $this->webhooks = [
            $this->webhook('payment_voided', [], '2025-01-01T10:09:00Z'),
            $this->webhook('payment_approved', ['response_code' => '10000'], '2025-01-01T10:01:00Z'),
        ];
        $this->reconcilerSettles(AttemptStore::STATE_FAILED, AttemptQuoteRestorer::RESTORED);

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $this->poll()->outcome);
    }

    public function testConflictingEventsAreNotTrustedWhileTheGatewayIsUnsure(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt();
        $this->webhooks = [
            $this->webhook('payment_approved', ['response_code' => '10000']),
            $this->webhook('payment_voided', []),
        ];
        $this->reconciler->expects($this->once())->method('reconcile')->willReturnArgument(0);

        $component = $this->poll();

        $this->assertTrue($component->isPolling);
        $this->assertSame([], $component->redirects);
    }

    public function testKeepsPollingWhilePendingWithinTheWait(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt(60);
        $this->webhooks = [$this->webhook('payment_pending', [])];
        $this->reconciler->expects($this->never())->method('reconcile');

        $component = $this->poll();

        $this->assertTrue($component->isPolling);
        $this->assertSame([], $component->redirects);
    }

    public function testTimeoutKeepsTheAttemptPendingAndTheCartClosed(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt(CheckoutComMBWayStatus::MAX_WAIT_SECONDS);
        $this->reconciler->expects($this->once())->method('reconcile')->willReturnArgument(0);
        $this->messages->expects($this->never())->method('addErrorMessage');

        $component = $this->poll();

        $this->assertFalse($component->isPolling);
        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_TIMEOUT, $component->outcome);
        $this->assertSame([], $component->redirects);
        $this->assertSame(AttemptStore::STATE_PLACED, $this->store->stateOf());
        $this->assertSame(self::QUOTE_ID, $this->store->getOpenForQuote(self::QUOTE_ID)['quote_id']);
        $this->assertSame(1, $this->session->values[PaymentAttempt::SESSION_KEY]);
    }

    public function testTimeoutWithAConfirmedDeclineRestoresTheCart(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt(CheckoutComMBWayStatus::MAX_WAIT_SECONDS);
        $this->reconcilerSettles(AttemptStore::STATE_FAILED, AttemptQuoteRestorer::RESTORED);

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_DECLINED, $component->outcome);
        $this->assertSame(['https://shop.test/hyva_checkout/index'], $component->redirects);
    }

    public function testDoesNotReplaceAnotherCartTheShopperStarted(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt();
        $this->webhooks = [$this->webhook('payment_declined', ['response_code' => '20051'])];
        $this->reconcilerSettles(AttemptStore::STATE_FAILED, AttemptQuoteRestorer::KEPT_OTHER_CART);
        $this->messages->expects($this->once())->method('addNoticeMessage');

        $component = $this->poll();

        $this->assertSame(['https://shop.test/checkout/cart'], $component->redirects);
    }

    public function testIgnoresEventsOfAnotherPayment(): void
    {
        $this->resolver->method('resolve')->willReturn($this->createOrder());
        $this->recordAttempt();
        $this->webhooks = [$this->webhook('payment_declined', ['response_code' => '20051'], null, 'pay_other')];

        $this->assertTrue($this->poll()->isPolling);
    }

    public function testNothingToWaitFor(): void
    {
        $this->resolver->method('resolve')->willReturn(null);

        $component = $this->poll();

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_NOT_FOUND, $component->outcome);
        $this->assertSame(['https://shop.test/checkout/cart'], $component->redirects);
    }

    public function testAttemptOfAnotherOrderIsNotUsed(): void
    {
        $this->recordAttempt();
        $this->session->values['last_order_id'] = 43;
        $this->resolver->method('resolve')->willReturn(null);

        $this->assertSame(CheckoutComMBWayStatus::OUTCOME_NOT_FOUND, $this->poll()->outcome);
    }

    private function reconcilerSettles(string $state, ?string $restoreResult): void
    {
        $this->reconciler->method('reconcile')->willReturnCallback(
            function (array $attempt) use ($state, $restoreResult) {
                $this->store->transition((int)$attempt['attempt_id'], [AttemptStore::STATE_PLACED], $state);
                $result = $this->store->get((int)$attempt['attempt_id']);

                // Only the request whose claim did the cleanup gets the restore result
                return $restoreResult === null ? $result : [AttemptReconciler::RESTORE_RESULT => $restoreResult] + $result;
            }
        );
    }

    private function poll(): CheckoutComMBWayStatus
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->with('order_id = ?', self::ORDER_ID)->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturnCallback(fn () => $this->webhooks);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $url = $this->createMock(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(fn ($path) => 'https://shop.test/' . $path);

        $config = $this->createMock(MbWay::class);
        $config->method('getMbWayAdditionalSuccessStates')->willReturn([]);

        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $component = new class(
            new Json(),
            $this->createMock(LoggerInterface::class),
            $this->messages,
            $config,
            $resource,
            $url,
            $this->resolver,
            new PaymentAttempt($this->session, $this->store, $storeManager),
            $this->reconciler,
            $this->gatewayPayments
        ) extends CheckoutComMBWayStatus {
            public array $redirects = [];

            public function redirect($url, $navigate = false)
            {
                $this->redirects[] = $url;
            }
        };

        $component->checkOrderStatus();

        return $component;
    }

    private function recordAttempt(int $ageSeconds = 30): void
    {
        $this->store->ageSeconds = $ageSeconds;
        $attempt = $this->store->add([
            'state' => AttemptStore::STATE_PLACED,
            'quote_id' => self::QUOTE_ID,
            'reference' => self::INCREMENT_ID,
            'payment_id' => self::PAYMENT_ID,
            'source' => 'mbway',
            'order_id' => self::ORDER_ID,
            'increment_id' => self::INCREMENT_ID,
        ]);
        $this->session->values[PaymentAttempt::SESSION_KEY] = $attempt['attempt_id'];
    }

    private function webhook(
        string $type,
        array $data,
        ?string $createdOn = null,
        string $paymentId = self::PAYMENT_ID
    ): array {
        static $id = 0;

        return [
            'id' => ++$id,
            'event_type' => $type,
            'event_data' => json_encode([
                'type' => $type,
                'created_on' => $createdOn ?? '2025-01-01T10:00:00Z',
                'data' => $data + [
                    'id' => $paymentId,
                    'reference' => self::INCREMENT_ID,
                    'response_summary' => 'Declined',
                ],
            ]),
        ];
    }

    private function createOrder(): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getEntityId')->willReturn(self::ORDER_ID);
        $order->method('getIncrementId')->willReturn(self::INCREMENT_ID);
        $order->method('getQuoteId')->willReturn(self::QUOTE_ID);
        $order->method('getCreatedAt')->willReturn('2023-11-14 22:00:00');

        return $order;
    }
}
