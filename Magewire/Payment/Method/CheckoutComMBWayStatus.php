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
use Magebit\CheckoutComPayment\ViewModel\MbWay as Config;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Framework\Encryption\EncryptorInterface;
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
 * gone (the gateway deletes it after a failed payment when configured to), MAX_WAIT_SECONDS after the order
 * was placed, or on an error. The template then shows a message for the outcome instead of the waiting text.
 * Only a reported failure gives the shopper the cart back; after the wait the payment may still complete in
 * the MB WAY app, so the order and its cart are left as they are.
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
     * Webhook event types of a payment that succeeded
     */
    private const SUCCESS_EVENT_TYPES = [
        'payment_approved',
        'payment_captured',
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
     * The order this page was opened for, as "<entity id>:<signature>", set on mount
     *
     * Every poll resolves the session's latest order; if that is not this order (the shopper placed a newer
     * one in another tab), the page stops instead of acting on, or consuming the success session of, the newer
     * order. The value is browser-writable, so it is signed with the store's crypt key: a missing, reset or
     * altered value also stops polling.
     *
     * @var string
     */
    public string $orderBinding = '';

    /**
     * @param JsonSerializer $jsonSerializer
     * @param LoggerInterface $logger
     * @param ManagerInterface $messageManager
     * @param Config $config
     * @param ResourceConnection $resourceConnection
     * @param UrlInterface $urlBuilder
     * @param MbWayOrderResolver $orderResolver
     * @param AttemptQuoteRestorer $quoteRestorer
     * @param DateTime $dateTime
     * @param EncryptorInterface $encryptor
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
        private readonly DateTime $dateTime,
        private readonly EncryptorInterface $encryptor,
    ) {
    }

    /**
     * Bind this page to the order it was opened for
     *
     * @return void
     */
    public function mount(): void
    {
        try {
            $orderId = (int)$this->orderResolver->resolve()?->getEntityId();
            $this->orderBinding = $orderId > 0 ? $orderId . ':' . $this->signOrderId($orderId) : '';
        } catch (Throwable $e) {
            $this->logger->error('Checkout.com MB WAY: could not resolve the order on mount', [
                'error' => $e->getMessage(),
            ]);
        }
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

        try {
            $order = $this->orderResolver->resolve();

            if ($order === null) {
                $this->conclude(self::OUTCOME_NOT_FOUND);
                return;
            }

            if ($this->getBoundOrderId() !== (int)$order->getEntityId()) {
                // Not bound on mount, binding altered, or the session now points at a newer order: leave the
                // order to its own page
                $this->stopPolling(self::OUTCOME_NOT_FOUND);
                return;
            }

            $status = $this->getPaymentStatus(
                $this->getWebhooksForOrder(
                    (int)$order->getEntityId(),
                    (string)$order->getIncrementId(),
                    $this->getPaymentId($order)
                )
            );

            if ($status['state'] === self::OUTCOME_SUCCESS) {
                $this->conclude(self::OUTCOME_SUCCESS);
                return;
            }

            if ($status['state'] === self::OUTCOME_DECLINED) {
                $this->conclude(self::OUTCOME_DECLINED, $order, $status['summary']);
                return;
            }

            if ($this->hasTimedOut($order)) {
                // The payment may still be approved in the MB WAY app: keep the order and its cart as they are
                $this->logger->warning('Checkout.com MB WAY: no payment outcome received in time', [
                    'order_increment' => $order->getIncrementId(),
                    'max_wait_seconds' => self::MAX_WAIT_SECONDS,
                ]);
                $this->stopPolling(self::OUTCOME_TIMEOUT);
            }
            // Otherwise all events are pending or unknown: continue polling
        } catch (Throwable $e) {
            $this->logger->error('Error checking order status via webhooks', [
                'order_increment' => $order?->getIncrementId() ?? 'unknown',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            $this->stopPolling(self::OUTCOME_ERROR);
        }
    }

    /**
     * Stop polling and send the shopper on
     *
     * On a reported failure the cart of this order is given back (only that quote, and only if it is not
     * active already) and the shopper is sent back to the checkout with a message. When the session already
     * holds a newer cart with items, that cart is kept: the shopper is told the old order was not paid and is
     * sent to the cart.
     *
     * @param string $outcome OUTCOME_SUCCESS, OUTCOME_DECLINED or OUTCOME_NOT_FOUND
     * @param OrderInterface|null $order the polled order of a failure
     * @param string|null $summary gateway response summary of a failure
     * @return void
     */
    private function conclude(string $outcome, ?OrderInterface $order = null, ?string $summary = null): void
    {
        $this->stopPolling($outcome);

        if ($outcome === self::OUTCOME_SUCCESS) {
            $this->redirect($this->urlBuilder->getUrl('checkout/onepage/success'));
            return;
        }

        if ($order !== null) {
            try {
                if ($this->quoteRestorer->hasOtherActiveCart((int)$order->getQuoteId())) {
                    // A late outcome from an old status tab: keep the shopper's newer cart
                    $this->messageManager->addErrorMessage(__(
                        'The MB WAY payment for order %1 was not completed, so that order was not paid.'
                        . ' Your current cart has been kept.',
                        $order->getIncrementId()
                    ));
                    $this->redirect($this->urlBuilder->getUrl('checkout/cart'));
                    return;
                }

                $this->quoteRestorer->restore((int)$order->getQuoteId(), $order);
            } catch (Throwable $e) {
                $this->logger->error('Checkout.com MB WAY: the cart could not be restored', [
                    'quote_id' => $order->getQuoteId(),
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
     * Get the order id this page was bound to on mount, or 0 when the binding is missing or not authentic
     *
     * @return int
     */
    private function getBoundOrderId(): int
    {
        $parts = explode(':', $this->orderBinding, 2);
        if (count($parts) !== 2 || !ctype_digit($parts[0])) {
            return 0;
        }

        $orderId = (int)$parts[0];

        return $orderId > 0 && hash_equals($this->signOrderId($orderId), $parts[1]) ? $orderId : 0;
    }

    /**
     * Sign an order id for the binding
     *
     * @param int $orderId
     * @return string
     */
    private function signOrderId(int $orderId): string
    {
        return $this->encryptor->hash('checkoutcom-mbway-status|' . $orderId);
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
     * Whether MAX_WAIT_SECONDS have passed since the order was placed
     *
     * @param OrderInterface $order
     * @return bool
     * @throws Exception
     */
    private function hasTimedOut(OrderInterface $order): bool
    {
        if (!$order->getCreatedAt()) {
            return false;
        }

        // Magento stores created_at in UTC
        $createdAt = (new DateTimeImmutable((string)$order->getCreatedAt(), new DateTimeZone('UTC')))->getTimestamp();

        return $this->dateTime->gmtTimestamp() - $createdAt >= self::MAX_WAIT_SECONDS;
    }

    /**
     * Get the Checkout.com payment id the gateway stored on the order's payment
     *
     * The checkoutcom/magento2 module keeps it in the payment's additional information under transaction_info.id
     * (Utilities::setPaymentData()).
     *
     * @param OrderInterface $order
     * @return string|null null when the order has none
     */
    private function getPaymentId(OrderInterface $order): ?string
    {
        $additionalInformation = $order->getPayment()?->getAdditionalInformation();
        $paymentId = is_array($additionalInformation)
            ? ($additionalInformation['transaction_info']['id'] ?? null)
            : null;

        return is_string($paymentId) && $paymentId !== '' ? $paymentId : null;
    }

    /**
     * Get all webhooks stored for the given order
     *
     * Looks the webhooks up by the indexed order_id column the Checkout.com module stores them with (the rows
     * stay when the order is deleted), and keeps only the events whose payment reference is the order number
     * and, when the order has a Checkout.com payment id, whose payment id (data.id) is that id: with the same
     * order number in several stores, the gateway can store another payment's webhook under this order.
     *
     * @param int $orderId order entity id
     * @param string $orderIncrement order number
     * @param string|null $paymentId Checkout.com payment id stored on the order, if any
     * @return array[] rows with the event type and the decoded event data
     */
    private function getWebhooksForOrder(int $orderId, string $orderIncrement, ?string $paymentId): array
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

            if (is_array($eventData)
                && ($eventData['data']['reference'] ?? null) === $orderIncrement
                && ($paymentId === null || ($eventData['data']['id'] ?? null) === $paymentId)
            ) {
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
     * Definitive outcomes decide first: a success (response code 10000, payment approved or captured) and
     * then a failure (a decline code or a terminal event such as an expiry). An admin-configured additional
     * success state (e.g. payment_pending) only counts when no definitive event arrived, so a pending event
     * can never win over an expiry or decline polled at the same time.
     *
     * @param array[] $events
     * @return array{state: string, summary: string|null} state is OUTCOME_SUCCESS, OUTCOME_DECLINED or ''
     */
    private function getPaymentStatus(array $events): array
    {
        $hasSuccess = false;
        $hasAdditionalSuccess = false;
        $hasFailure = false;
        $summary = null;

        foreach ($events as $event) {
            $eventType = $event['type'];
            $eventData = $event['data'];

            $responseCode = $eventData['response_code'] ?? $eventData['data']['response_code'] ?? null;
            $responseSummary = $eventData['response_summary'] ?? $eventData['data']['response_summary'] ?? null;

            // Definitive success: response code 10000, or the payment was approved or captured
            if ((int)$responseCode === self::SUCCESS_CODE || in_array($eventType, self::SUCCESS_EVENT_TYPES, true)) {
                $hasSuccess = true;
            }

            // Admin-configured additional success event: only used when nothing definitive arrived
            if ($this->isEventInAdditionalSuccessStates($eventType)) {
                $hasAdditionalSuccess = true;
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

        if ($hasFailure) {
            return ['state' => self::OUTCOME_DECLINED, 'summary' => $summary];
        }

        return ['state' => $hasAdditionalSuccess ? self::OUTCOME_SUCCESS : '', 'summary' => null];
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
