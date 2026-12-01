<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Magewire\Payment\Method;

use Magento\Framework\App\ResourceConnection;
use Exception;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magebit\CheckoutComPayment\ViewModel\MbWay as Config;
use Magewirephp\Magewire\Component;
use Psr\Log\LoggerInterface;

/**
 * MB WAY waiting page: polls the Checkout.com webhooks stored for the order of the current checkout session.
 *
 * Every public property and method of a Magewire component can be set or called from the browser, so the
 * order is always resolved from the checkout session on the server and only `isPolling` and
 * `checkOrderStatus()` are public.
 */
class CheckoutComMBWayStatus extends Component
{
    /**
     * Payment method code of the orders this page reports on
     */
    public const METHOD_CODE = 'checkoutcom_apm';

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
     * Whether the template keeps polling; browser-writable, so it only ever switches polling on or off
     *
     * @var bool
     */
    public bool $isPolling = true;

    /**
     * @param CheckoutSession $checkoutSession
     * @param JsonSerializer $jsonSerializer
     * @param LoggerInterface $logger
     * @param ManagerInterface $messageManager
     * @param Config $config
     * @param ResourceConnection $resourceConnection
     * @param UrlInterface $urlBuilder
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly JsonSerializer $jsonSerializer,
        private readonly LoggerInterface $logger,
        private readonly ManagerInterface $messageManager,
        private readonly Config $config,
        private readonly ResourceConnection $resourceConnection,
        private readonly UrlInterface $urlBuilder,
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

        try {
            $order = $this->getSessionOrder();

            if ($order === null) {
                $this->stopPolling();
                return;
            }

            $matchingWebhooks = $this->getWebhooksForOrder($order);

            if (empty($matchingWebhooks)) {
                return;
            }

            $allEvents = [];

            foreach ($matchingWebhooks as $webhook) {
                try {
                    $eventData = $this->jsonSerializer->unserialize($webhook['event_data']);
                    $eventType = $webhook['event_type'];

                    $allEvents[] = [
                        'id' => $webhook['id'],
                        'type' => $eventType,
                        'data' => $eventData
                    ];
                } catch (Exception $e) {
                    $this->logger->error('Failed to parse webhook event data', [
                        'webhook_id' => $webhook['id'],
                        'error' => $e->getMessage()
                    ]);
                }
            }

            // Determine the most definitive status from all events
            if (!empty($allEvents)) {
                $this->handleMultipleWebhookEvents($allEvents);
            }
        } catch (Exception $e) {
            $this->logger->error('Error checking order status via webhooks', [
                'order_increment' => $order?->getIncrementId() ?? 'unknown',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            $this->stopPolling();
        }
    }

    /**
     * Stop polling
     *
     * @return void
     */
    private function stopPolling(): void
    {
        $this->isPolling = false;
    }

    /**
     * Get the last order placed in this checkout session, if it was paid with an alternative payment method
     *
     * @return OrderInterface|null
     */
    private function getSessionOrder(): ?OrderInterface
    {
        $order = $this->checkoutSession->getLastRealOrder();

        if (!$order->getEntityId() || !$order->getIncrementId()) {
            return null;
        }

        $payment = $order->getPayment();

        if (!$payment || $payment->getMethod() !== self::METHOD_CODE) {
            return null;
        }

        return $order;
    }

    /**
     * Get all webhooks stored for the given order
     *
     * Looks the webhooks up by the indexed order_id column the Checkout.com module stores them with, and keeps
     * only the events whose payment reference is the order's increment id.
     *
     * @param OrderInterface $order
     * @return array
     */
    private function getWebhooksForOrder(OrderInterface $order): array
    {
        $orderIncrement = (string)$order->getIncrementId();

        try {
            $connection = $this->resourceConnection->getConnection();
            $tableName = $this->resourceConnection->getTableName('checkoutcom_webhooks');

            $select = $connection->select()
                ->from($tableName, ['id', 'event_type', 'event_data'])
                ->where('order_id = ?', (int)$order->getEntityId())
                ->order('id ASC');

            $webhooks = $connection->fetchAll($select);

            $verifiedWebhooks = [];
            foreach ($webhooks as $webhook) {
                try {
                    $eventData = $this->jsonSerializer->unserialize($webhook['event_data']);
                    $webhookReference = $eventData['data']['reference'] ?? null;

                    if ($webhookReference === $orderIncrement) {
                        $verifiedWebhooks[] = $webhook;
                    }
                } catch (Exception $e) {
                    $this->logger->error('Failed to parse webhook during verification', [
                        'webhook_id' => $webhook['id'],
                        'error' => $e->getMessage()
                    ]);
                }
            }

            return $verifiedWebhooks;
        } catch (Exception $e) {
            $this->logger->error('Failed to execute direct webhook query', [
                'order_increment' => $orderIncrement,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }

    /**
     * Handle multiple webhook events and determine the most definitive status
     *
     * @param array $allEvents
     * @return void
     */
    private function handleMultipleWebhookEvents(array $allEvents): void
    {
        $hasSuccessCode = false;
        $hasFailureCode = false;
        $hasAdditionalSuccessEvent = false;
        $lastResponseSummary = 'Unknown';

        // Analyze all events to find the most definitive status
        foreach ($allEvents as $event) {
            $eventType = $event['type'];
            $eventData = $event['data'];

            $responseCode = $eventData['response_code'] ?? $eventData['data']['response_code'] ?? null;
            $responseSummary = $eventData['response_summary'] ?? $eventData['data']['response_summary'] ?? 'Unknown';

            $lastResponseSummary = $responseSummary;

            // Check for definitive success (response code 10000)
            if ((int)$responseCode === self::SUCCESS_CODE) {
                $hasSuccessCode = true;
            }

            // Check for definitive failure (response code 20000+ or in failed codes list)
            if ((int)$responseCode >= 20000 || in_array((int)$responseCode, self::FAILED_CODES)) {
                $hasFailureCode = true;
            }

            // Check for admin-configured additional success events
            if ($this->isEventInAdditionalSuccessStates((string)$eventType)) {
                $hasAdditionalSuccessEvent = true;
            }
        }

        if ($hasSuccessCode || $hasAdditionalSuccessEvent) {
            $this->stopPolling();
            $this->redirect($this->urlBuilder->getUrl('checkout/onepage/success'));
            return;
        }

        if ($hasFailureCode) {
            $this->checkoutSession->restoreQuote();
            $this->messageManager->addErrorMessage(
                __('Your payment was declined. Reason: %1', $lastResponseSummary)
            );
            $this->stopPolling();
            $this->redirect($this->urlBuilder->getUrl('hyva_checkout/index'));
            return;
        }
        // If we reach here, all events are pending or unknown - continue polling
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
