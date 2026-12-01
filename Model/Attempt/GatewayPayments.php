<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Attempt;

use Checkout\Payments\PaymentsClient;
use Checkout\Payments\PaymentsQueryFilter;
use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Asks Checkout.com what happened to a payment: by payment id, by reference, and per payment action
 *
 * Every answer comes from an authenticated API call through the gateway's API client, so it can be used to
 * release a retry hold. A failed lookup returns null ("unknown"), never a terminal outcome.
 */
class GatewayPayments
{
    /**
     * The payment is (or may still become) money taken from the shopper
     */
    public const OUTCOME_PAID = 'paid';

    /**
     * The payment is confirmed not to be taken, or was given back in full
     */
    public const OUTCOME_UNPAID = 'unpaid';

    /**
     * The payment has no final outcome yet
     */
    public const OUTCOME_PENDING = 'pending';

    /**
     * Gateway payment statuses with no money taken, or all of it given back
     */
    private const UNPAID_STATUSES = ['Declined', 'Canceled', 'Cancelled', 'Expired', 'Voided', 'Refunded'];

    /**
     * Gateway payment statuses that still wait for the shopper or the scheme
     */
    private const PENDING_STATUSES = ['Pending', 'Retry Scheduled'];

    /**
     * @param ApiHandlerService $apiHandler
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ApiHandlerService $apiHandler,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Get the payment details
     *
     * @param string $paymentId
     * @return array|null null when the lookup failed
     */
    public function getDetails(string $paymentId): ?array
    {
        if ($paymentId === '') {
            return null;
        }

        try {
            $details = $this->getClient()->getPaymentDetails($paymentId);

            return is_array($details) && isset($details['status']) ? $details : null;
        } catch (Throwable $e) {
            $this->logFailure('details', $paymentId, $e);

            return null;
        }
    }

    /**
     * Find the payments sent with a reference
     *
     * @param string $reference
     * @return array[]|null the payments, or null when the lookup failed
     */
    public function findByReference(string $reference): ?array
    {
        if ($reference === '') {
            return null;
        }

        try {
            $filter = new PaymentsQueryFilter();
            $filter->reference = $reference;
            $filter->limit = 10;
            $response = $this->getClient()->getPaymentsList($filter);
        } catch (Throwable $e) {
            $this->logFailure('search', $reference, $e);

            return null;
        }

        if (!is_array($response) || !isset($response['data']) || !is_array($response['data'])) {
            return null;
        }

        return array_values(array_filter(
            $response['data'],
            static fn ($payment) => is_array($payment) && ($payment['reference'] ?? null) === $reference
        ));
    }

    /**
     * Get the outcome of a payment action (void, refund)
     *
     * @param string $paymentId
     * @param string $actionId
     * @return string|null OUTCOME_PAID when the action was declined (the money is still taken), OUTCOME_UNPAID
     *                     when it was approved, OUTCOME_PENDING when the gateway has not decided, null on error
     */
    public function getActionOutcome(string $paymentId, string $actionId): ?string
    {
        try {
            $actions = $this->getClient()->getPaymentActions($paymentId);
        } catch (Throwable $e) {
            $this->logFailure('actions', $paymentId, $e);

            return null;
        }

        // The SDK returns the action list under "items"
        foreach (is_array($actions['items'] ?? null) ? $actions['items'] : [] as $action) {
            if (!is_array($action) || ($action['id'] ?? null) !== $actionId || !isset($action['approved'])) {
                continue;
            }

            return $action['approved'] ? self::OUTCOME_UNPAID : self::OUTCOME_PAID;
        }

        return self::OUTCOME_PENDING;
    }

    /**
     * Classify a gateway payment status
     *
     * Anything that is not known to be unpaid or pending counts as paid, so an unknown status never releases a
     * hold.
     *
     * @param string $status
     * @return string one of the OUTCOME_* constants
     */
    public static function classify(string $status): string
    {
        if (in_array($status, self::UNPAID_STATUSES, true)) {
            return self::OUTCOME_UNPAID;
        }

        if (in_array($status, self::PENDING_STATUSES, true)) {
            return self::OUTCOME_PENDING;
        }

        return self::OUTCOME_PAID;
    }

    /**
     * Get the payments client for the current store
     *
     * @return PaymentsClient
     */
    private function getClient(): PaymentsClient
    {
        $api = $this->apiHandler->init($this->storeManager->getStore()->getCode(), ScopeInterface::SCOPE_STORE);

        return $api->getCheckoutApi()->getPaymentsClient();
    }

    /**
     * Log a failed lookup
     *
     * @param string $lookup
     * @param string $subject
     * @param Throwable $exception
     * @return void
     */
    private function logFailure(string $lookup, string $subject, Throwable $exception): void
    {
        $this->logger->warning('Checkout.com: payment ' . $lookup . ' lookup failed', [
            'subject' => $subject,
            'error' => $exception->getMessage(),
        ]);
    }
}
