<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Magewire\Payment\Method;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptReconciler;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;
use Magebit\CheckoutComPayment\Model\Order\MbWayOrderResolver;
use Magebit\CheckoutComPayment\Model\Quote\AttemptQuoteRestorer;
use Magebit\CheckoutComPayment\Model\Session\PaymentAttempt;
use Magebit\CheckoutComPayment\ViewModel\MbWay as Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magewirephp\Magewire\Component;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * MB WAY waiting page: follows the payment of the current checkout session's MB WAY order.
 *
 * Every public property and method of a Magewire component can be set or called from the browser, so the
 * order and its payment attempt are always resolved from the checkout session on the server. The public
 * `isPolling` and `outcome` properties only drive the template; `checkOrderStatus()` is the `wire:poll` target.
 *
 * The outcome comes from the Checkout.com webhooks stored for the order, matched to the attempt's payment id
 * and ordered by event time; when they conflict (e.g. an approval followed by a void), when the order is gone
 * without a decisive event, or when the wait is over, the gateway is asked for the payment's status.
 *
 * - Paid: success page.
 * - Confirmed unpaid: the attempt is released and only then is the cart given back (unless the shopper started
 *   another cart meanwhile).
 * - Still unknown after MAX_WAIT_SECONDS: polling stops and the shopper is told the confirmation will come by
 *   email; the attempt keeps the cart on hold and the cart is not given back.
 */
class CheckoutComMBWayStatus extends Component
{
    /**
     * How long to wait for the payment outcome, counted from the payment request
     */
    public const MAX_WAIT_SECONDS = 600;

    /**
     * Outcomes shown by the template once polling stopped
     */
    public const OUTCOME_SUCCESS = 'success';
    public const OUTCOME_DECLINED = 'declined';
    public const OUTCOME_TIMEOUT = 'timeout';
    public const OUTCOME_NOT_FOUND = 'not_found';
    public const OUTCOME_ERROR = 'error';

    /**
     * Internal state of a payment that has no outcome yet
     */
    private const PENDING = '';

    /**
     * Gateway response code of a successful payment
     */
    private const SUCCESS_CODE = 10000;

    /**
     * Webhook event types after which the payment can no longer succeed
     *
     * The failed-payment events of checkoutcom/magento2 (WebhookInterface::FAILED_PAYMENT_EVENTS, including the
     * payment_cancelled spelling of releases before 7.6.3) and the authentication failures.
     */
    private const TERMINAL_EVENT_TYPES = [
        'payment_declined',
        'payment_expired',
        'payment_canceled',
        'payment_cancelled',
        'payment_voided',
        'payment_capture_declined',
        'payment_authentication_failed',
        'authentication_failed',
        'authentication_expired',
    ];

    /**
     * Whether the template keeps polling; browser-writable, so it only ever switches polling on or off
     *
     * @var bool
     */
    public bool $isPolling = true;

    /**
     * Outcome shown once polling stopped (one of the OUTCOME_* constants); browser-writable, so it only ever
     * selects which fixed message the template shows
     *
     * @var string
     */
    public string $outcome = '';

    /**
     * @param JsonSerializer $jsonSerializer
     * @param LoggerInterface $logger
     * @param ManagerInterface $messageManager
     * @param Config $config
     * @param ResourceConnection $resourceConnection
     * @param UrlInterface $urlBuilder
     * @param MbWayOrderResolver $orderResolver
     * @param AttemptQuoteRestorer $quoteRestorer
     * @param PaymentAttempt $paymentAttempt
     * @param AttemptStore $attemptStore
     * @param AttemptReconciler $reconciler
     * @param GatewayPayments $gatewayPayments
     */
    public function __construct(
        private readonly JsonSerializer $jsonSerializer,
        private readonly LoggerInterface $logger,
        private readonly ManagerInterface $messageManager,
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly UrlInterface $urlBuilder,
        private readonly MbWayOrderResolver $orderResolver,
        private readonly AttemptQuoteRestorer $quoteRestorer,
        private readonly PaymentAttempt $paymentAttempt,
        private readonly AttemptStore $attemptStore,
        private readonly AttemptReconciler $reconciler,
        private readonly GatewayPayments $gatewayPayments,
    ) {
    }

    /**
     * Check the current order status through webhook data and, where needed, the gateway
     *
     * @return void
     */
    public function checkOrderStatus(): void
    {
        if (!$this->isPolling) {
            return;
        }

        $order = null;
        $attempt = null;

        try {
            $order = $this->orderResolver->resolve();
            $attempt = $this->paymentAttempt->getMbWayAttempt();

            if ($attempt === null && $order !== null) {
                // An order placed before attempts were recorded: follow the payment stored on the order
                $attempt = $this->getAttemptFromOrder($order);
            }

            if ($attempt === null) {
                $this->stopPolling(self::OUTCOME_NOT_FOUND);
                $this->messageManager->addErrorMessage($this->getFailureMessage(self::OUTCOME_NOT_FOUND, null));
                $this->redirect($this->urlBuilder->getUrl('checkout/cart'));
                return;
            }

            $status = $this->getPaymentStatus($attempt, $order);

            if ($status['state'] === self::OUTCOME_SUCCESS) {
                $this->concludeSuccess($attempt, $status['confirmed']);
                return;
            }

            if ($status['state'] === self::OUTCOME_DECLINED) {
                $this->concludeDeclined($attempt, $order, $status['summary']);
                return;
            }

            if ($this->hasTimedOut($attempt, $order)) {
                $this->logger->warning('Checkout.com MB WAY: no payment outcome received in time', [
                    'order_increment' => $attempt['increment_id'],
                    'payment_id' => $attempt['payment_id'],
                    'max_wait_seconds' => self::MAX_WAIT_SECONDS,
                ]);
                // The payment may still be approved: keep the attempt pending and the cart closed
                $this->stopPolling(self::OUTCOME_TIMEOUT);
            }
            // Otherwise all events are pending or unknown: continue polling
        } catch (Throwable $e) {
            $this->logger->error('Error checking order status via webhooks', [
                'order_increment' => $order?->getIncrementId() ?? ($attempt['increment_id'] ?? 'unknown'),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            $this->stopPolling(self::OUTCOME_ERROR);
        }
    }

    /**
     * Conclude a paid MB WAY payment
     *
     * An outcome that only an admin-configured "additional success state" event reports is not a confirmed
     * payment: the attempt then stays pending, and the webhook path settles it.
     *
     * @param array $attempt
     * @param bool $confirmed whether the payment is confirmed paid
     * @return void
     */
    private function concludeSuccess(array $attempt, bool $confirmed): void
    {
        $this->stopPolling(self::OUTCOME_SUCCESS);

        if ($confirmed) {
            $this->releaseAttempt($attempt, AttemptStore::STATE_COMPLETED);
        } elseif (!empty($attempt['attempt_id'])) {
            $this->paymentAttempt->forget((int)$attempt['attempt_id']);
        }

        $this->redirect($this->urlBuilder->getUrl('checkout/onepage/success'));
    }

    /**
     * Conclude an MB WAY payment confirmed not taken: release the attempt, then give the cart back
     *
     * @param array $attempt
     * @param OrderInterface|null $order
     * @param string|null $summary gateway response summary of the failure
     * @return void
     */
    private function concludeDeclined(array $attempt, ?OrderInterface $order, ?string $summary): void
    {
        $this->stopPolling(self::OUTCOME_DECLINED);
        $this->releaseAttempt($attempt, AttemptStore::STATE_FAILED);

        $restoreResult = AttemptQuoteRestorer::NOT_FOUND;

        try {
            $restoreResult = $this->quoteRestorer->restore((int)$attempt['quote_id'], $order);
        } catch (Throwable $e) {
            $this->logger->error('Checkout.com MB WAY: the cart could not be restored', [
                'quote_id' => $attempt['quote_id'],
                'error' => $e->getMessage(),
            ]);
        }

        $this->messageManager->addErrorMessage($this->getFailureMessage(self::OUTCOME_DECLINED, $summary));

        if ($restoreResult === AttemptQuoteRestorer::KEPT_OTHER_CART) {
            $this->messageManager->addNoticeMessage(__(
                'Your current cart was kept. The items of the unpaid order were not added back to it.'
            ));
        }

        $restored = in_array(
            $restoreResult,
            [AttemptQuoteRestorer::RESTORED, AttemptQuoteRestorer::ALREADY_ACTIVE],
            true
        );
        $this->redirect($this->urlBuilder->getUrl($restored ? 'hyva_checkout/index' : 'checkout/cart'));
    }

    /**
     * Release the polled attempt and forget it in the session, only if it is still the session's attempt
     *
     * @param array $attempt
     * @param string $state
     * @return void
     */
    private function releaseAttempt(array $attempt, string $state): void
    {
        if (empty($attempt['attempt_id'])) {
            return;
        }

        $this->attemptStore->transition((int)$attempt['attempt_id'], [AttemptStore::STATE_PLACED], $state);
        $this->paymentAttempt->forget((int)$attempt['attempt_id']);
    }

    /**
     * Stop polling
     *
     * @param string $outcome
     * @return void
     */
    private function stopPolling(string $outcome): void
    {
        $this->isPolling = false;
        $this->outcome = $outcome;
    }

    /**
     * Get the message shown after the redirect for an unsuccessful outcome
     *
     * @param string $outcome
     * @param string|null $summary
     * @return Phrase
     */
    private function getFailureMessage(string $outcome, ?string $summary): Phrase
    {
        return match ($outcome) {
            self::OUTCOME_DECLINED => $summary !== null && $summary !== ''
                ? __('Your payment was declined. Reason: %1', $summary)
                : __('Your MB WAY payment was not completed. Please try again or choose another payment method.'),
            default => __('We could not find an MB WAY payment waiting for confirmation.'),
        };
    }

    /**
     * Determine the payment outcome
     *
     * @param array $attempt
     * @param OrderInterface|null $order
     * @return array{state: string, summary: string|null, confirmed: bool} state is OUTCOME_SUCCESS,
     *         OUTCOME_DECLINED or PENDING; confirmed is false for a success only an additional success state reports
     * @throws Exception
     */
    private function getPaymentStatus(array $attempt, ?OrderInterface $order): array
    {
        // Already settled, e.g. by a webhook through the reconciler
        if ($attempt['state'] ?? null) {
            if ($attempt['state'] === AttemptStore::STATE_COMPLETED) {
                return ['state' => self::OUTCOME_SUCCESS, 'summary' => null, 'confirmed' => true];
            }

            if ($attempt['state'] === AttemptStore::STATE_FAILED) {
                return ['state' => self::OUTCOME_DECLINED, 'summary' => null, 'confirmed' => true];
            }
        }

        $status = $this->getStatusFromEvents(
            $this->getWebhooksForPayment((int)$attempt['order_id'], (string)$attempt['payment_id'])
        );

        if ($status['conflict']
            || ($status['state'] === self::PENDING && ($order === null || $this->hasTimedOut($attempt, $order)))
        ) {
            return ['state' => $this->lookUpOutcome($attempt), 'summary' => $status['summary'], 'confirmed' => true];
        }

        return $status;
    }

    /**
     * Ask the gateway for the payment's outcome
     *
     * @param array $attempt
     * @return string OUTCOME_SUCCESS, OUTCOME_DECLINED or PENDING
     */
    private function lookUpOutcome(array $attempt): string
    {
        if (!empty($attempt['attempt_id'])) {
            $state = $this->reconciler->reconcile($attempt)['state'];

            return match ($state) {
                AttemptStore::STATE_COMPLETED => self::OUTCOME_SUCCESS,
                AttemptStore::STATE_FAILED => self::OUTCOME_DECLINED,
                default => self::PENDING,
            };
        }

        $details = $this->gatewayPayments->getDetails((string)$attempt['payment_id']);

        return match ($details === null ? null : GatewayPayments::classify((string)$details['status'])) {
            GatewayPayments::OUTCOME_PAID => self::OUTCOME_SUCCESS,
            GatewayPayments::OUTCOME_UNPAID => self::OUTCOME_DECLINED,
            default => self::PENDING,
        };
    }

    /**
     * Build an attempt-like record from an order that has no recorded attempt
     *
     * @param OrderInterface $order
     * @return array|null
     */
    private function getAttemptFromOrder(OrderInterface $order): ?array
    {
        $info = $order->getPayment()?->getAdditionalInformation();
        $paymentId = is_array($info) ? (string)($info['transaction_info']['id'] ?? '') : '';

        if ($paymentId === '') {
            return null;
        }

        return [
            'attempt_id' => null,
            'state' => null,
            'payment_id' => $paymentId,
            'order_id' => (int)$order->getEntityId(),
            'increment_id' => (string)$order->getIncrementId(),
            'quote_id' => (int)$order->getQuoteId(),
            'age_seconds' => null,
        ];
    }

    /**
     * Whether the wait for the payment outcome is over
     *
     * @param array $attempt
     * @param OrderInterface|null $order
     * @return bool
     * @throws Exception
     */
    private function hasTimedOut(array $attempt, ?OrderInterface $order): bool
    {
        if (isset($attempt['age_seconds'])) {
            return (int)$attempt['age_seconds'] >= self::MAX_WAIT_SECONDS;
        }

        if ($order === null || !$order->getCreatedAt()) {
            return false;
        }

        $createdAt = (new DateTimeImmutable((string)$order->getCreatedAt(), new DateTimeZone('UTC')))
            ->getTimestamp();

        return time() - $createdAt >= self::MAX_WAIT_SECONDS;
    }

    /**
     * Get the webhooks stored for the order that belong to the attempt's payment, in event time order
     *
     * Looks the webhooks up by the indexed order_id column the Checkout.com module stores them with (the rows
     * stay when the order is deleted), and keeps only the events of the attempt's payment id, so events of an
     * earlier or later payment for the same order number are never mixed in.
     *
     * @param int $orderId order entity id
     * @param string $paymentId gateway payment id
     * @return array[] rows with the event type and the decoded event data
     */
    private function getWebhooksForPayment(int $orderId, string $paymentId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $tableName = $this->resourceConnection->getTableName('checkoutcom_webhooks');

        $select = $connection->select()
            ->from($tableName, ['id', 'event_type', 'event_data'])
            ->where('order_id = ?', $orderId)
            ->order('id ASC');

        $events = [];

        foreach ($connection->fetchAll($select) as $webhook) {
            try {
                $eventData = $this->jsonSerializer->unserialize($webhook['event_data']);
            } catch (Exception $e) {
                $this->logger->error('Failed to parse webhook event data', [
                    'webhook_id' => $webhook['id'],
                    'error' => $e->getMessage()
                ]);
                continue;
            }

            if (is_array($eventData) && ($eventData['data']['id'] ?? null) === $paymentId) {
                $events[] = [
                    'row' => (int)$webhook['id'],
                    'time' => strtotime((string)($eventData['created_on'] ?? '')) ?: 0,
                    'type' => (string)$webhook['event_type'],
                    'data' => $eventData,
                ];
            }
        }

        usort($events, static fn (array $a, array $b) => [$a['time'], $a['row']] <=> [$b['time'], $b['row']]);

        return $events;
    }

    /**
     * Determine the outcome the events report
     *
     * @param array[] $events in event time order
     * @return array{state: string, summary: string|null, conflict: bool, confirmed: bool}
     */
    private function getStatusFromEvents(array $events): array
    {
        $hasSuccess = false;
        $isPaid = false;
        $hasFailure = false;
        $summary = null;

        foreach ($events as $event) {
            $eventType = $event['type'];
            $eventData = $event['data'];

            $responseCode = $eventData['response_code'] ?? $eventData['data']['response_code'] ?? null;
            $responseSummary = $eventData['response_summary'] ?? $eventData['data']['response_summary'] ?? null;

            // Definitive failure: a decline code, or an event after which the payment can no longer succeed
            if ((int)$responseCode >= 20000 || in_array($eventType, self::TERMINAL_EVENT_TYPES, true)) {
                $hasFailure = true;
                $summary = is_scalar($responseSummary) ? (string)$responseSummary : $summary;
                continue;
            }

            // Definitive success (response code 10000) or an admin-configured additional success event
            if ((int)$responseCode === self::SUCCESS_CODE) {
                $hasSuccess = $isPaid = true;
            } elseif ($this->isEventInAdditionalSuccessStates($eventType)) {
                $hasSuccess = true;
            }
        }

        if ($hasSuccess && $hasFailure) {
            // e.g. approved, then voided: only the gateway knows which one stands
            return ['state' => self::PENDING, 'summary' => $summary, 'conflict' => true, 'confirmed' => false];
        }

        $state = $hasSuccess ? self::OUTCOME_SUCCESS : ($hasFailure ? self::OUTCOME_DECLINED : self::PENDING);

        return [
            'state' => $state,
            'summary' => $hasFailure ? $summary : null,
            'conflict' => false,
            'confirmed' => $isPaid || $hasFailure,
        ];
    }

    /**
     * Check if the event type is configured as an additional success state
     *
     * @param string $eventType
     * @return bool
     */
    private function isEventInAdditionalSuccessStates(string $eventType): bool
    {
        $states = $this->config->getMbWayAdditionalSuccessStates();
        return in_array($eventType, $states, true);
    }
}
