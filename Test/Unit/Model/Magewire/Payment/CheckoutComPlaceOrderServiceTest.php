<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Magewire\Payment;

use Checkout\CheckoutApiException;
use Checkout\HttpMetadata;
use CheckoutCom\Magento2\Gateway\Config\Config;
use CheckoutCom\Magento2\Helper\Logger;
use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Methods\CardPaymentMethod;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use CheckoutCom\Magento2\Model\Service\MethodHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderHandlerService;
use CheckoutCom\Magento2\Model\Service\OrderStatusHandlerService;
use CheckoutCom\Magento2\Model\Service\PaymentErrorHandlerService;
use CheckoutCom\Magento2\Model\Service\QuoteHandlerService;
use Hyva\Checkout\Model\Magewire\Payment\AbstractOrderData;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComApm;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComCard;
use Magebit\CheckoutComPayment\Model\Apm\ApmDataValidator;
use Magebit\CheckoutComPayment\Model\Apm\MbWayAvailability;
use Magebit\CheckoutComPayment\Model\Apm\MbWayPaymentRequest;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptContext;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptOrders;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptReconciler;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magebit\CheckoutComPayment\Model\Attempt\FailedAttemptCleaner;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;
use Magebit\CheckoutComPayment\Model\Attempt\QuotePlacementGuard;
use Magebit\CheckoutComPayment\Model\Attempt\StoreScope;
use Magebit\CheckoutComPayment\Model\Magewire\Payment\CheckoutComPlaceOrderService;
use Magebit\CheckoutComPayment\Model\Payment\GatewayAmount;
use Magebit\CheckoutComPayment\Model\Payment\PaymentReversal;
use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
use Magebit\CheckoutComPayment\Model\Session\PaymentAttempt;
use Magebit\CheckoutComPayment\Test\Unit\Stub\CheckoutSessionStub;
use Magebit\CheckoutComPayment\Test\Unit\Stub\InMemoryAttemptStore;
use Magebit\CheckoutComPayment\ViewModel\MbWay;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Model\MethodInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment as QuotePayment;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class CheckoutComPlaceOrderServiceTest extends TestCase
{
    private const QUOTE_ID = 7;
    private const STORE_ID = 1;
    private const RESERVED_ID = '000000100';
    private const ORDER_ENTITY_ID = 4711;
    private const VALID = ['http_metadata' => 'valid'];
    private const UNRECONCILED = 'We could not complete your order, but your payment may have been taken. Please do'
        . ' not pay again; contact us and quote reference 000000200.';
    private const REVERSAL_PENDING = 'Your order could not be completed, so we are cancelling your payment. Please do'
        . ' not pay again until the cancellation is confirmed; this usually takes a few minutes.';
    private const UNKNOWN = 'We could not confirm whether your payment went through. Please do not pay again yet:'
        . ' we are checking it with the payment provider, and a payment taken without an order is given back'
        . ' automatically. Please try again in a few minutes.';

    private CheckoutSessionStub $session;
    private Config|MockObject $config;
    private QuoteHandlerService|MockObject $quoteHandler;
    private OrderHandlerService|MockObject $orderHandler;
    private OrderStatusHandlerService|MockObject $orderStatusHandler;
    private CardPaymentMethod|MockObject $gatewayMethod;
    private OrderRepositoryInterface|MockObject $orderRepository;
    private AttemptQuoteRestorer|MockObject $quoteRestorer;
    private PaymentReversal|MockObject $paymentReversal;
    private GatewayPayments|MockObject $gatewayPayments;
    private MbWayPaymentRequest|MockObject $mbWayRequest;
    private LoggerInterface|MockObject $psrLogger;
    private Utilities|MockObject $utilities;
    private InMemoryAttemptStore $store;
    private StoreManagerInterface|MockObject $storeManager;
    private AttemptOrders|MockObject $attemptOrders;
    private QuotePlacementGuard|MockObject $placementGuard;
    private AttemptContext $attemptContext;
    private array $calls = [];
    private string $orderState = 'new';
    private bool $orderDeleted = false;
    private ?Order $lastOrder = null;

    protected function setUp(): void
    {
        $this->session = $this->createSession();

        $this->config = $this->createMock(Config::class);
        $this->quoteHandler = $this->createMock(QuoteHandlerService::class);
        $this->quoteHandler->method('isQuote')->willReturn(true);
        $this->quoteHandler->method('getReference')->willReturn(self::RESERVED_ID);

        $this->orderHandler = $this->createMock(OrderHandlerService::class);
        $this->orderHandler->method('setMethodId')->willReturnSelf();
        $this->orderHandler->method('isOrder')->willReturnCallback(
            fn ($order) => $order instanceof Order && $order->getId() > 0
        );
        $this->orderHandler->method('getOrder')->willReturn($this->createMock(Order::class));

        $this->orderStatusHandler = $this->createMock(OrderStatusHandlerService::class);
        $this->gatewayMethod = $this->createMock(CardPaymentMethod::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->orderRepository->method('get')->willReturnCallback(function () {
            if ($this->orderDeleted || $this->lastOrder === null) {
                throw new NoSuchEntityException(__('gone'));
            }

            return $this->lastOrder;
        });
        $this->attemptOrders = $this->createMock(AttemptOrders::class);
        $this->attemptOrders->method('findLiveOrders')->willReturn([]);
        $this->placementGuard = $this->createMock(QuotePlacementGuard::class);
        $this->placementGuard->method('run')->willReturnCallback(fn ($quote, callable $placement) => $placement());
        $this->attemptContext = new AttemptContext();
        $this->quoteRestorer = $this->createMock(AttemptQuoteRestorer::class);
        $this->quoteRestorer->method('restore')->willReturnCallback(function () {
            $this->calls[] = 'restore';
            return AttemptQuoteRestorer::RESTORED;
        });
        $this->paymentReversal = $this->createMock(PaymentReversal::class);
        $this->gatewayPayments = $this->createMock(GatewayPayments::class);
        $this->mbWayRequest = $this->createMock(MbWayPaymentRequest::class);
        $this->psrLogger = $this->createMock(LoggerInterface::class);
        $this->utilities = $this->createMock(Utilities::class);
        $this->utilities->method('setPaymentData')->willReturnArgument(0);
        $this->store = new InMemoryAttemptStore();

        $store = $this->createMock(StoreInterface::class);
        $store->method('getCode')->willReturn('default');
        $store->method('getId')->willReturn(self::STORE_ID);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->storeManager->method('getStore')->willReturn($store);
    }

    public function testCompletesAnAuthorizedPaymentAndReleasesTheCart(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn($this->accepted());
        $order = $this->createOrder();
        $this->orderHandler->expects($this->once())->method('handleOrder')->willReturn($order);
        $this->orderRepository->expects($this->once())->method('save')->with($order);

        $service = $this->createService();

        $this->assertSame(self::ORDER_ENTITY_ID, $service->placeOrder($this->createQuote()));
        $this->assertSame('checkout/onepage/success', $service->getRedirectUrl($this->createQuote()));
        $this->assertSame(AttemptStore::STATE_COMPLETED, $this->store->stateOf());
        $this->assertSame('pay_1', $this->store->rows[1]['payment_id']);
        $this->assertSame(self::ORDER_ENTITY_ID, $this->store->rows[1]['order_id']);
        $this->assertSame(1000, $this->store->rows[1]['amount_minor']);
        $this->assertSame('EUR', $this->store->rows[1]['currency']);
        $this->assertSame(1, $this->session->values[PaymentAttempt::SESSION_KEY]);
        // The request's lease ends with it
        $this->assertNull($this->store->rows[1]['owner_token']);
    }

    public function testACompletedAttemptKeepsItsClaimSoTheQuoteIsNeverChargedAgain(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->expects($this->once())->method('sendPaymentRequest')->willReturn($this->accepted());
        $this->orderHandler->method('handleOrder')->willReturn($this->createOrder());

        $this->createService()->placeOrder($this->createQuote());

        // A stale second request for the same quote, from any session, is refused before any payment
        $this->session = $this->createSession();
        $this->assertRefused('This cart has already been ordered. Please check your orders before paying again.');
        $this->assertSame(AttemptStore::STATE_COMPLETED, $this->store->getOpenForQuote(self::QUOTE_ID)['state']);
        $this->assertCount(1, $this->store->rows);
    }

    public function testEveryPlacementRunsInsideThePlacementGuard(): void
    {
        $this->usePaymentFirst();
        $this->placementGuard = $this->createMock(QuotePlacementGuard::class);
        $this->placementGuard->expects($this->once())->method('run')->willThrowException(
            new LocalizedException(__('Your order is already being placed. Please wait a moment and do not pay again.'))
        );
        $this->gatewayMethod->expects($this->never())->method('sendPaymentRequest');
        $this->quoteHandler->expects($this->never())->method('getReference');

        $this->assertRefused('Your order is already being placed. Please wait a moment and do not pay again.');
        $this->assertSame([], $this->store->rows);
    }

    public function testTheQuoteIsClaimedBeforeAnOrderNumberIsReserved(): void
    {
        $this->usePaymentFirst();
        $this->quoteHandler = $this->createMock(QuoteHandlerService::class);
        $this->quoteHandler->method('isQuote')->willReturn(true);
        $this->quoteHandler->method('getReference')->willReturnCallback(function () {
            // The claim exists before the number is reserved
            $this->assertSame(AttemptStore::STATE_REQUESTED, $this->store->getOpenForQuote(self::QUOTE_ID)['state']);
            return self::RESERVED_ID;
        });
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn($this->accepted());
        $this->orderHandler->method('handleOrder')->willReturn($this->createOrder());

        $this->createService()->placeOrder($this->createQuote());
    }

    public function testCardRequestsCarryTheAttemptKeyInTheirMetadataContext(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willReturnCallback(function () {
            $this->calls[] = $this->attemptContext->getAttemptKey();
            return $this->accepted();
        });
        $this->orderHandler->method('handleOrder')->willReturn($this->createOrder());

        $this->createService()->placeOrder($this->createQuote());

        $this->assertSame(['key-1'], $this->calls);
        $this->assertNull($this->attemptContext->getAttemptKey());
    }

    public function testALostLeaseNeverCreatesTheOrderNorReverses(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willReturnCallback(function () {
            // While the request waited, its lease ran out and another request took the attempt over
            $this->store->rows[1]['owner_token'] = 'other-request';
            $this->store->rows[1]['state'] = AttemptStore::STATE_REVERSING;
            return $this->accepted();
        });
        $this->orderHandler->expects($this->never())->method('handleOrder');
        $this->paymentReversal->expects($this->never())->method('reverse');
        $this->quoteRestorer->expects($this->never())->method('restore');

        $this->assertRefused(self::REVERSAL_PENDING);
        $this->assertSame(AttemptStore::STATE_REVERSING, $this->store->stateOf());
    }

    public function testDeclineInPaymentFirstModeNeverRestoresAnotherOrdersCart(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')
            ->willReturn(self::VALID + ['status' => 'Declined', 'response_summary' => 'Insufficient Funds']);
        $this->orderHandler->expects($this->never())->method('handleOrder');
        $this->quoteRestorer->expects($this->never())->method('restore');
        $this->orderStatusHandler->expects($this->never())->method('handleFailedPayment');

        $this->assertRefused('Your payment was declined. Reason: Insufficient Funds');
        $this->assertSame(0, $this->session->restoreQuoteCalls);
        $this->assertSame(AttemptStore::STATE_FAILED, $this->store->stateOf());
        $this->assertNull($this->store->getOpenForQuote(self::QUOTE_ID));
    }

    public function testDeclineInOrderFirstModeCancelsTheOrderBeforeReopeningTheCart(): void
    {
        $this->useOrderFirst();
        $order = $this->createOrder();
        $this->orderHandler->method('handleOrder')->willReturn($order);
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn(self::VALID + ['status' => 'Declined']);

        $this->quoteRestorer->expects($this->once())->method('restore')->with(self::QUOTE_ID, $order);
        $this->orderStatusHandler->expects($this->once())->method('handleFailedPayment')->with($order)
            ->willReturnCallback(function () {
                $this->calls[] = 'cancel';
                $this->orderState = Order::STATE_CANCELED;
            });

        $this->assertRefused('Your payment was declined.');
        $this->assertSame(['cancel', 'restore'], $this->calls);
        $this->assertSame(0, $this->session->restoreQuoteCalls);
    }

    public function testFailingOrderCleanupKeepsTheCartClosed(): void
    {
        $this->useOrderFirst();
        $order = $this->createOrder();
        $this->orderHandler->method('handleOrder')->willReturn($order);
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn(self::VALID + ['status' => 'Declined']);

        $this->quoteRestorer->expects($this->never())->method('restore');
        $this->orderStatusHandler->expects($this->once())->method('handleFailedPayment')
            ->willThrowException(new \RuntimeException('cancel failed'));
        $this->psrLogger->expects($this->once())->method('critical')
            ->with('Checkout.com: failed payment could not be cleaned up');

        $this->assertRefused('Your payment was declined.');
    }

    public function testAcknowledgedVoidKeepsTheOrderAndTheHoldUntilConfirmed(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn($this->accepted());
        $order = $this->createOrder();
        $this->orderHandler->method('handleOrder')->willReturn($order);
        $this->orderRepository->method('save')->willThrowException(new CouldNotSaveException(__('db down')));

        $this->paymentReversal->expects($this->once())->method('reverse')
            ->with('pay_1', 'Authorized', self::RESERVED_ID, 'key-1', self::STORE_ID)
            ->willReturn(['result' => PaymentReversal::RESULT_REQUESTED, 'type' => 'void', 'action_id' => 'act_1']);
        // HTTP 202 is only an acknowledgement: the action has no outcome yet
        $this->gatewayPayments->method('getActionOutcome')->with('pay_1', 'act_1')
            ->willReturn(GatewayPayments::OUTCOME_PENDING);
        $this->gatewayPayments->method('getDetails')->willReturn(['status' => 'Authorized']);
        $this->orderHandler->expects($this->never())->method('deleteOrder');
        $this->quoteRestorer->expects($this->never())->method('restore');

        $this->assertRefused(self::REVERSAL_PENDING);
        $this->assertSame(AttemptStore::STATE_REVERSAL_PENDING, $this->store->stateOf());
        $this->assertSame('act_1', $this->store->rows[1]['reversal_action_id']);
        $this->assertSame(self::ORDER_ENTITY_ID, $this->store->rows[1]['order_id']);

        // Another attempt on the same cart, from a new session, is refused while the void is unconfirmed
        $this->session = $this->createSession();
        $this->gatewayMethod->expects($this->never())->method('sendPaymentRequest');
        $this->assertRefused(self::REVERSAL_PENDING);
    }

    public function testConfirmedVoidDeletesTheOrderThenReopensTheCartAndReleasesIt(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn($this->accepted());
        $order = $this->createOrder();
        $this->orderHandler->method('handleOrder')->willReturn($order);
        $this->orderRepository->method('save')->willThrowException(new CouldNotSaveException(__('db down')));

        $this->paymentReversal->method('reverse')
            ->willReturn(['result' => PaymentReversal::RESULT_REQUESTED, 'type' => 'void', 'action_id' => 'act_1']);
        $this->gatewayPayments->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_UNPAID);
        $this->orderHandler->expects($this->once())->method('deleteOrder')->with($order)
            ->willReturnCallback(function () {
                $this->calls[] = 'delete';
                $this->orderDeleted = true;
            });
        $this->psrLogger->expects($this->never())->method('critical');

        $this->assertRefused('Your order could not be completed, so your payment was cancelled. Please try again.');
        $this->assertSame(['delete', 'restore'], $this->calls);
        $this->assertSame(AttemptStore::STATE_REVERSED, $this->store->stateOf());
        $this->assertNull($this->store->getOpenForQuote(self::QUOTE_ID));
    }

    public function testDeclinedVoidKeepsTheHoldAndAsksForReconciliation(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn($this->accepted());
        $this->orderHandler->method('handleOrder')->willReturn($this->createOrder());
        $this->orderRepository->method('save')->willThrowException(new CouldNotSaveException(__('db down')));
        $this->paymentReversal->method('reverse')
            ->willReturn(['result' => PaymentReversal::RESULT_REQUESTED, 'type' => 'void', 'action_id' => 'act_1']);
        $this->gatewayPayments->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PAID);
        $this->orderHandler->expects($this->never())->method('deleteOrder');
        $this->quoteRestorer->expects($this->never())->method('restore');
        $this->psrLogger->expects($this->once())->method('critical')
            ->with($this->stringContains('was declined. Reconcile it manually.'));

        $this->assertRefused(str_replace('000000200', self::RESERVED_ID, self::UNRECONCILED));
        $this->assertSame(AttemptStore::STATE_UNRECONCILED, $this->store->stateOf());
    }

    public function testAsksToContactTheStoreWhenTheAcceptedPaymentCannotBeReversed(): void
    {
        $this->useOrderFirst();
        $order = $this->createOrder();
        $this->orderHandler->method('handleOrder')->willReturn($order);
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn($this->accepted());
        $this->utilities = $this->createMock(Utilities::class);
        $this->utilities->method('setPaymentData')->willThrowException(new \RuntimeException('broken'));

        $this->paymentReversal->expects($this->once())->method('reverse')
            ->willReturn(['result' => PaymentReversal::RESULT_FAILED, 'type' => null, 'action_id' => null]);
        $this->quoteRestorer->expects($this->never())->method('restore');
        $this->orderStatusHandler->expects($this->never())->method('handleFailedPayment');
        $this->psrLogger->expects($this->once())->method('critical')->with(
            $this->stringContains('could not be voided or refunded'),
            $this->callback(fn (array $context) => $context['payment_id'] === 'pay_1'
                && $context['quote_id'] === self::QUOTE_ID
                && $context['reference'] === '000000200')
        );

        $this->assertRefused(self::UNRECONCILED);
        $this->assertSame(AttemptStore::STATE_UNRECONCILED, $this->store->stateOf());

        // No silent retry: the same cart cannot be paid again, whatever the session
        $this->session = $this->createSession();
        $this->assertRefused(self::UNRECONCILED);
        $this->assertCount(1, $this->store->rows);
    }

    public function testAcceptedPendingPaymentIsHeldInsteadOfVoided(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willReturn($this->accepted('Pending'));
        $this->orderHandler->method('handleOrder')->willThrowException(new \RuntimeException('stock'));
        $this->paymentReversal->expects($this->never())->method('reverse');

        $this->assertRefused(self::UNKNOWN);
        $this->assertSame(AttemptStore::STATE_ACCEPTED, $this->store->stateOf());
    }

    public function testLostPaymentResponseIsNeverReleasedBecauseTheLookupFindsNothing(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->expects($this->once())->method('sendPaymentRequest')
            ->willThrowException(new CheckoutApiException('cURL error 28: timed out'));
        $this->gatewayPayments->expects($this->exactly(3))->method('findByReference')
            ->with(self::RESERVED_ID, self::STORE_ID)->willReturn([]);
        $this->psrLogger->expects($this->once())->method('critical')
            ->with($this->stringContains('no payment of an attempt with an unknown outcome could be found'));

        $this->assertRefused(self::UNKNOWN);
        $this->assertSame(AttemptStore::STATE_REQUESTED, $this->store->stateOf());

        // Within the grace period nothing found does not release the hold
        $this->assertRefused(self::UNKNOWN);

        // Still nothing after the grace period: the hold stays, for a manual reconciliation
        $this->store->ageSeconds = AttemptReconciler::UNKNOWN_OUTCOME_GRACE_SECONDS;
        $this->assertRefused(str_replace('000000200', self::RESERVED_ID, self::UNRECONCILED));
        $this->assertSame(AttemptStore::STATE_NEEDS_RECONCILIATION, $this->store->stateOf(1));
        $this->assertCount(1, $this->store->rows);
    }

    public function testLostPaymentResponseThatWasTakenIsReversed(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willThrowException(
            $this->apiException(502)
        );
        $this->gatewayPayments->method('findByReference')
            ->willReturn([['id' => 'pay_9', 'status' => 'Authorized', 'reference' => self::RESERVED_ID]]);
        $this->paymentReversal->expects($this->once())->method('reverse')
            ->with('pay_9', 'Authorized', self::RESERVED_ID, 'key-1', self::STORE_ID)
            ->willReturn(['result' => PaymentReversal::RESULT_REQUESTED, 'type' => 'void', 'action_id' => 'act_9']);
        $this->gatewayPayments->method('getActionOutcome')->willReturn(GatewayPayments::OUTCOME_PENDING);
        $this->gatewayPayments->method('getDetails')->willReturn([
            'status' => 'Authorized',
            'reference' => self::RESERVED_ID,
            'metadata' => ['magebit_attempt' => 'key-1'],
        ]);

        $this->assertRefused(self::REVERSAL_PENDING);
        $this->assertSame(AttemptStore::STATE_REVERSAL_PENDING, $this->store->stateOf());
    }

    public function testAnotherAttemptsPaymentWithTheSameReferenceIsNeverRefunded(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willThrowException($this->apiException(502));
        $this->gatewayPayments->method('findByReference')
            ->willReturn([['id' => 'pay_old', 'status' => 'Captured', 'reference' => self::RESERVED_ID]]);
        // An older payment that reused the order number: another attempt's key in its metadata
        $this->gatewayPayments->method('getDetails')->with('pay_old')->willReturn([
            'status' => 'Captured',
            'reference' => self::RESERVED_ID,
            'amount' => 1000,
            'currency' => 'EUR',
            'metadata' => ['magebit_attempt' => 'key-of-an-older-attempt'],
        ]);
        $this->paymentReversal->expects($this->never())->method('reverse');

        $this->assertRefused(self::UNKNOWN);
        $this->assertSame(AttemptStore::STATE_REQUESTED, $this->store->stateOf());
        $this->assertNull($this->store->rows[1]['payment_id']);
    }

    public function testRefusedPaymentRequestReleasesTheCart(): void
    {
        $this->usePaymentFirst();
        $this->gatewayMethod->method('sendPaymentRequest')->willThrowException($this->apiException(422));
        $this->gatewayPayments->expects($this->never())->method('findByReference');

        $this->assertRefused('The transaction could not be processed.');
        $this->assertSame(AttemptStore::STATE_FAILED, $this->store->stateOf());
        $this->assertNull($this->store->getOpenForQuote(self::QUOTE_ID));
    }

    public function testPendingPaymentOfAnotherSessionBlocksTheCart(): void
    {
        $this->store->add(['state' => AttemptStore::STATE_PLACED, 'payment_id' => 'pay_7']);
        $this->gatewayPayments->method('getDetails')->with('pay_7')->willReturn(['status' => 'Pending']);
        $this->gatewayMethod->expects($this->never())->method('sendPaymentRequest');

        $this->assertRefused(
            'A payment for this cart is still waiting for confirmation. Please do not pay again; you will receive'
            . ' an email once it is confirmed.'
        );
    }

    public function testDeclinedPendingPaymentReleasesTheCartForANewAttempt(): void
    {
        $this->usePaymentFirst();
        $this->store->add(['state' => AttemptStore::STATE_PLACED, 'payment_id' => 'pay_7']);
        $this->gatewayPayments->method('getDetails')->with('pay_7')->willReturn(['status' => 'Declined']);
        $this->gatewayMethod->expects($this->once())->method('sendPaymentRequest')->willReturn($this->accepted());
        $this->orderHandler->method('handleOrder')->willReturn($this->createOrder());

        $this->assertSame(self::ORDER_ENTITY_ID, $this->createService()->placeOrder($this->createQuote()));
        $this->assertSame(AttemptStore::STATE_FAILED, $this->store->stateOf(1));
        $this->assertSame(AttemptStore::STATE_COMPLETED, $this->store->stateOf(2));
    }

    public function testRefusesAnIncompleteMbWayPayloadBeforeReservingAnOrder(): void
    {
        $this->useOrderFirst();
        $this->session->values[CheckoutComApm::SELECTED_APM] = 'mbway';
        $this->session->values[CheckoutComApm::APM_DATA] = ['mbway' => ['country_code' => '351', 'number' => '9x']];

        $this->quoteHandler->expects($this->never())->method('getReference');
        $this->orderHandler->expects($this->never())->method('handleOrder');
        $this->mbWayRequest->expects($this->never())->method('send');

        $this->assertRefused(
            'Please enter a valid country code and phone number using digits only.',
            'checkoutcom_apm'
        );

        $this->session->values[CheckoutComApm::APM_DATA] = ['mbway' => ['country_code' => '351']];
        $this->assertRefused('Please complete all required fields for MB WAY payment.', 'checkoutcom_apm');
    }

    public function testRefusesMbWayInAnotherCurrency(): void
    {
        $this->usePaymentFirst();
        $this->selectMbWay();
        $this->mbWayRequest->expects($this->never())->method('send');

        $this->assertRefused('MB WAY is only available for payments in euro.', 'checkoutcom_apm', 'USD');
    }

    public function testSendsMbWayThroughItsOwnRequestAndWaitsOnTheStatusPage(): void
    {
        $this->usePaymentFirst();
        $this->selectMbWay(['source' => 'evil']);
        $this->gatewayMethod->expects($this->never())->method('sendPaymentRequest');
        $this->mbWayRequest->expects($this->once())->method('send')
            ->with(
                $this->isInstanceOf(Quote::class),
                [
                    'methodId' => 'checkoutcom_apm',
                    'source' => 'mbway',
                    'country_code' => '351',
                    'number' => '912345678',
                ],
                10.0,
                'EUR',
                self::RESERVED_ID,
                'key-1'
            )
            ->willReturn(self::VALID + ['id' => 'pay_1', 'status' => 'Pending']);
        $this->orderHandler->method('handleOrder')->willReturn($this->createOrder());

        $service = $this->createService();

        $this->assertSame(self::ORDER_ENTITY_ID, $service->placeOrder($this->createQuote('checkoutcom_apm')));
        $this->assertSame('checkout_com/onepage/status', $service->getRedirectUrl($this->createQuote()));
        $this->assertSame(AttemptStore::STATE_PLACED, $this->store->stateOf());
        $this->assertSame('mbway', $this->store->rows[1]['source']);
        $this->assertSame(self::QUOTE_ID, $this->store->getOpenForQuote(self::QUOTE_ID)['quote_id']);
    }

    public function testRefusesAnUnknownMethodAndAMissingToken(): void
    {
        $this->orderHandler->expects($this->never())->method('handleOrder');

        $this->assertRefused('The selected payment method is not available.', 'free');

        unset($this->session->values[CheckoutComCard::PAYMENT_TOKEN]);
        $this->assertRefused('Please enter valid card details.');
    }

    private function assertRefused(
        string $message,
        string $method = 'checkoutcom_card_payment',
        string $currency = 'EUR'
    ): void {
        $service = $this->createService();

        try {
            $service->placeOrder($this->createQuote($method, $currency));
            $this->fail('The order was placed');
        } catch (LocalizedException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($message, $service->getErrorMessage());
        }
    }

    private function selectMbWay(array $extra = []): void
    {
        $this->session->values[CheckoutComApm::SELECTED_APM] = 'mbway';
        $this->session->values[CheckoutComApm::APM_DATA] = [
            'mbway' => ['country_code' => '351', 'number' => '912345678'] + $extra,
        ];
    }

    private function usePaymentFirst(): void
    {
        $this->config->method('isPaymentWithPaymentFirst')->willReturn(true);
        $this->config->method('isPaymentWithOrderFirst')->willReturn(false);
    }

    private function useOrderFirst(): void
    {
        $this->config->method('isPaymentWithPaymentFirst')->willReturn(false);
        $this->config->method('isPaymentWithOrderFirst')->willReturn(true);
    }

    private function accepted(string $status = 'Authorized'): array
    {
        return self::VALID + ['id' => 'pay_1', 'status' => $status];
    }

    private function apiException(int $status): CheckoutApiException
    {
        $exception = new CheckoutApiException('The API response status code (' . $status . ') does not indicate success.');
        $exception->http_metadata = new HttpMetadata('', $status, [], '1.1');

        return $exception;
    }

    private function createSession(): CheckoutSessionStub
    {
        return new CheckoutSessionStub([
            CheckoutComCard::PAYMENT_TOKEN => 'tok_123',
            'last_real_order_id' => '000000001',
            'last_order_id' => 1,
            'last_quote_id' => 1,
        ]);
    }

    private function createService(): CheckoutComPlaceOrderService
    {
        $methodHandler = $this->createMock(MethodHandlerService::class);
        $methodHandler->method('get')->willReturn($this->gatewayMethod);

        $api = $this->createMock(ApiHandlerService::class);
        $api->method('init')->willReturnSelf();
        $api->method('isValidResponse')->willReturnCallback(
            fn (array $response) => ($response['http_metadata'] ?? null) === 'valid'
        );

        $cleaner = new FailedAttemptCleaner(
            $this->config,
            $this->orderHandler,
            $this->orderStatusHandler,
            $this->quoteRestorer,
            $this->orderRepository,
            $this->createMock(OrderManagementInterface::class)
        );
        $storeScope = $this->createMock(StoreScope::class);
        $storeScope->method('run')->willReturnCallback(fn ($storeId, callable $callable) => $callable());
        $reconciler = new AttemptReconciler(
            $this->store,
            $this->gatewayPayments,
            $this->paymentReversal,
            $cleaner,
            $this->orderRepository,
            $this->attemptOrders,
            $storeScope,
            $this->psrLogger,
            2,
            0
        );
        $gatewayAmount = $this->createMock(GatewayAmount::class);
        $gatewayAmount->method('toMinorUnits')->willReturnCallback(fn (float $amount) => (int)round($amount * 100));
        $mbWayAvailability = $this->createMock(MbWayAvailability::class);
        $mbWayAvailability->method('isAvailable')->willReturn(true);

        return new CheckoutComPlaceOrderService(
            storeManager: $this->storeManager,
            scopeConfig: $this->createMock(ScopeConfigInterface::class),
            quoteHandler: $this->quoteHandler,
            orderHandler: $this->orderHandler,
            orderStatusHandler: $this->orderStatusHandler,
            methodHandler: $methodHandler,
            apiHandler: $api,
            paymentErrorHandler: $this->createMock(PaymentErrorHandlerService::class),
            utilities: $this->utilities,
            logger: $this->createMock(Logger::class),
            psrLogger: $this->psrLogger,
            session: $this->session,
            orderRepository: $this->orderRepository,
            json: new Json(),
            config: $this->config,
            cartManagement: $this->createMock(CartManagementInterface::class),
            apmDataValidator: new ApmDataValidator($this->createMock(MbWay::class)),
            paymentAttempt: new PaymentAttempt($this->session, $this->store, $this->storeManager),
            attemptStore: $this->store,
            attemptReconciler: $reconciler,
            failedAttemptCleaner: $cleaner,
            mbWayPaymentRequest: $this->mbWayRequest,
            placementGuard: $this->placementGuard,
            attemptContext: $this->attemptContext,
            gatewayAmount: $gatewayAmount,
            mbWayAvailability: $mbWayAvailability,
            orderData: $this->createMock(AbstractOrderData::class)
        );
    }

    private function createQuote(string $method = 'checkoutcom_card_payment', string $currency = 'EUR'): Quote
    {
        $methodInstance = $this->createMock(MethodInterface::class);
        $methodInstance->method('getCode')->willReturn($method);

        $payment = $this->createMock(QuotePayment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getMethodInstance')->willReturn($methodInstance);

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getStoreId', 'getPayment', 'getReservedOrderId'])
            ->addMethods(['getGrandTotal', 'getQuoteCurrencyCode'])
            ->getMock();
        $quote->method('getId')->willReturn(self::QUOTE_ID);
        $quote->method('getStoreId')->willReturn(self::STORE_ID);
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getReservedOrderId')->willReturn(self::RESERVED_ID);
        $quote->method('getGrandTotal')->willReturn(10.0);
        $quote->method('getQuoteCurrencyCode')->willReturn($currency);

        return $quote;
    }

    private function createOrder(): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(self::ORDER_ENTITY_ID);
        $order->method('getEntityId')->willReturn(self::ORDER_ENTITY_ID);
        $order->method('getIncrementId')->willReturn('000000200');
        $order->method('getQuoteId')->willReturn(self::QUOTE_ID);
        $order->method('getGrandTotal')->willReturn(10.0);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $order->method('getState')->willReturnCallback(fn () => $this->orderState);
        $this->lastOrder = $order;

        return $order;
    }
}
