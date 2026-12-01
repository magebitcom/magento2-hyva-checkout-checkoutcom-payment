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
 * MB WAY waiting page: polls the Checkout.com webhooks stored for the order of the current checkout session.
 *
 * Every public property and method of a Magewire component can be set or called from the browser, so the
 * order is always resolved from the checkout session on the server. The public `isPolling` and `outcome`
 * properties only drive the template; `checkOrderStatus()` is the `wire:poll` target.
 *
 * Polling always ends: on a success, on a failure (response code or terminal event type), when the order is
 * gone (the gateway deletes it after a failed payment when configured to), after MAX_WAIT_SECONDS, or on an
 * error. The template then shows a message for the outcome instead of the waiting text.
 */
class CheckoutComMBWayStatus extends Component
{
    /**
     * How long to wait for the payment outcome, counted from placing the order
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
     * Gateway response code of a successful payment
     */
    private const SUCCESS_CODE = 10000;

    /**
     * Gateway response codes of a failed payment
     */
    private const FAILED_CODES = [
        20000,
        20017,
        20003,
        20120,
        20019
    ];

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
    ) {
    }

    /**
     * Check the current order status through webhook data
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

            if ($order === null && $attempt === null) {
                $this->conclude(self::OUTCOME_NOT_FOUND);
                return;
            }

            $orderId = $order !== null ? (int)$order->getEntityId() : (int)$attempt['order_id'];
            $incrementId = $order !== null ? (string)$order->getIncrementId() : (string)$attempt['increment_id'];
            $quoteId = $order !== null ? (int)$order->getQuoteId() : (int)$attempt['quote_id'];

            $status = $this->getPaymentStatus($this->getWebhooksForOrder($orderId, $incrementId));

            if ($status['state'] === self::OUTCOME_SUCCESS && $order !== null) {
                $this->conclude(self::OUTCOME_SUCCESS);
                return;
            }

            // A failure, or the order is gone: the gateway deletes it after a failed payment when configured to
            if ($status['state'] === self::OUTCOME_DECLINED || $order === null) {
                $this->conclude(self::OUTCOME_DECLINED, $quoteId, $order, $status['summary']);
                return;
            }

            if ($this->hasTimedOut($order, $attempt)) {
                $this->logger->warning('Checkout.com MB WAY: no payment outcome received in time', [
                    'order_increment' => $incrementId,
                    'max_wait_seconds' => self::MAX_WAIT_SECONDS,
                ]);
                $this->conclude(self::OUTCOME_TIMEOUT, $quoteId, $order);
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
     * Stop polling and send the shopper on
     *
     * On a failure or timeout the cart of this order is given back (only that quote, and only if it is not
     * active already) and the shopper is sent back with a message.
     *
     * @param string $outcome
     * @param int $quoteId quote of the polled order
     * @param OrderInterface|null $order the polled order, when it still exists
     * @param string|null $summary gateway response summary of a failure
     * @return void
     */
    private function conclude(
        string $outcome,
        int $quoteId = 0,
        ?OrderInterface $order = null,
        ?string $summary = null
    ): void {
        $this->stopPolling($outcome);
        $this->paymentAttempt->clear();

        if ($outcome === self::OUTCOME_SUCCESS) {
            $this->redirect($this->urlBuilder->getUrl('checkout/onepage/success'));
            return;
        }

        if ($quoteId > 0) {
            try {
                $this->quoteRestorer->restore($quoteId, $order);
            } catch (Throwable $e) {
                $this->logger->error('Checkout.com MB WAY: the cart could not be restored', [
                    'quote_id' => $quoteId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->messageManager->addErrorMessage($this->getFailureMessage($outcome, $summary));
        $this->redirect($this->urlBuilder->getUrl(
            $outcome === self::OUTCOME_DECLINED ? 'hyva_checkout/index' : 'checkout/cart'
        ));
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
            self::OUTCOME_TIMEOUT => __(
                'We did not receive a confirmation of your MB WAY payment in time. If you approved it in the'
                . ' MB WAY app, you will receive an order confirmation by email; otherwise please try again.'
            ),
            default => __('We could not find an MB WAY payment waiting for confirmation.'),
        };
    }

    /**
     * Whether the wait for the payment outcome is over
     *
     * @param OrderInterface|null $order
     * @param array|null $attempt
     * @return bool
     * @throws Exception
     */
    private function hasTimedOut(?OrderInterface $order, ?array $attempt): bool
    {
        $startedAt = (int)($attempt['started_at'] ?? 0);

        if ($startedAt <= 0 && $order !== null && $order->getCreatedAt()) {
            $startedAt = (new DateTimeImmutable((string)$order->getCreatedAt(), new DateTimeZone('UTC')))
                ->getTimestamp();
        }

        return $startedAt > 0 && $this->paymentAttempt->now() - $startedAt >= self::MAX_WAIT_SECONDS;
    }

    /**
     * Get all webhooks stored for the given order
     *
     * Looks the webhooks up by the indexed order_id column the Checkout.com module stores them with (the rows
     * stay when the order is deleted), and keeps only the events whose payment reference is the order number.
     *
     * @param int $orderId order entity id
     * @param string $orderIncrement order number
     * @return array[] rows with the event type and the decoded event data
     */
    private function getWebhooksForOrder(int $orderId, string $orderIncrement): array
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

            if (is_array($eventData) && ($eventData['data']['reference'] ?? null) === $orderIncrement) {
                $events[] = [
                    'type' => (string)$webhook['event_type'],
                    'data' => $eventData,
                ];
            }
        }

        return $events;
    }

    /**
     * Determine the most definitive payment status from all events
     *
     * @param array[] $events
     * @return array{state: string, summary: string|null} state is OUTCOME_SUCCESS, OUTCOME_DECLINED or ''
     */
    private function getPaymentStatus(array $events): array
    {
        $hasSuccess = false;
        $hasFailure = false;
        $summary = null;

        foreach ($events as $event) {
            $eventType = $event['type'];
            $eventData = $event['data'];

            $responseCode = $eventData['response_code'] ?? $eventData['data']['response_code'] ?? null;
            $responseSummary = $eventData['response_summary'] ?? $eventData['data']['response_summary'] ?? null;

            // Definitive success (response code 10000) or an admin-configured additional success event
            if ((int)$responseCode === self::SUCCESS_CODE || $this->isEventInAdditionalSuccessStates($eventType)) {
                $hasSuccess = true;
            }

            // Definitive failure: a decline code, or an event after which the payment can no longer succeed
            if ((int)$responseCode >= 20000
                || in_array((int)$responseCode, self::FAILED_CODES, true)
                || in_array($eventType, self::TERMINAL_EVENT_TYPES, true)
            ) {
                $hasFailure = true;
                $summary = is_scalar($responseSummary) ? (string)$responseSummary : $summary;
            }
        }

        if ($hasSuccess) {
            return ['state' => self::OUTCOME_SUCCESS, 'summary' => null];
        }

        return ['state' => $hasFailure ? self::OUTCOME_DECLINED : '', 'summary' => $summary];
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
