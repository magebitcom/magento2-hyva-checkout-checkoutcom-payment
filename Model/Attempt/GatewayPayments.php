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
 * Every answer comes from an authenticated API call through the gateway's API client, initialised with the
 * credentials of the attempt's own store (ApiHandlerService::init() reads the secret key, environment and client id
 * per store), whatever store the current request runs in. A failed lookup returns null ("unknown"), never a
 * terminal outcome.
 */
class GatewayPayments
{
    /**
     * The payment is (or may still become) money taken from the shopper
     */
    public const OUTCOME_PAID = 'paid';

    /**
     * The payment is confirmed not to be taken
     */
    public const OUTCOME_UNPAID = 'unpaid';

    /**
     * The payment has no final outcome yet
     */
    public const OUTCOME_PENDING = 'pending';

    /**
     * Payment metadata key carrying the attempt key
     */
    public const ATTEMPT_METADATA_KEY = 'magebit_attempt';

    /**
     * How far before the attempt's start a payment without the attempt key may have been requested (clock skew)
     */
    public const OWNERSHIP_CLOCK_SKEW_SECONDS = 30;

    /**
     * Gateway payment statuses with no money taken
     */
    private const UNPAID_STATUSES = ['Declined', 'Canceled', 'Cancelled', 'Expired', 'Voided'];

    /**
     * Gateway payment statuses that still wait for the shopper or the scheme
     */
    private const PENDING_STATUSES = ['Pending', 'Retry Scheduled'];

    /**
     * Gateway payment statuses of a payment given back to the shopper (reversal confirmed)
     */
    private const GIVEN_BACK_STATUSES = ['Voided', 'Refunded'];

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
     * @param int|null $storeId store whose credentials to use; null for the current store
     * @return array|null null when the lookup failed
     */
    public function getDetails(string $paymentId, ?int $storeId = null): ?array
    {
        if ($paymentId === '') {
            return null;
        }

        try {
            $details = $this->getClient($storeId)->getPaymentDetails($paymentId);

            return is_array($details) && isset($details['status']) ? $details : null;
        } catch (Throwable $e) {
            $this->logFailure('details', $paymentId, $e);

            return null;
        }
    }

    /**
     * Find the payments sent with a reference
     *
     * The list only names candidates: ownership and outcome are always decided from getDetails().
     *
     * @param string $reference
     * @param int|null $storeId
     * @return array[]|null the payments, or null when the lookup failed
     */
    public function findByReference(string $reference, ?int $storeId = null): ?array
    {
        if ($reference === '') {
            return null;
        }

        try {
            $filter = new PaymentsQueryFilter();
            $filter->reference = $reference;
            $filter->limit = 10;
            $response = $this->getClient($storeId)->getPaymentsList($filter);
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
     * @param int|null $storeId
     * @return string|null OUTCOME_PAID when the action was declined (the money is still taken), OUTCOME_UNPAID
     *                     when it was approved, OUTCOME_PENDING when the gateway has not decided, null on error
     */
    public function getActionOutcome(string $paymentId, string $actionId, ?int $storeId = null): ?string
    {
        try {
            $actions = $this->getClient($storeId)->getPaymentActions($paymentId);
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
     * Classify a gateway payment status alone (a just-received payment response)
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
     * Classify authenticated payment details
     *
     * Unpaid only for a terminal unpaid status (Declined, Expired, Canceled, Voided) with nothing captured: e.g.
     * a declined capture leaves the authorization in place and counts as paid.
     *
     * @param array $details
     * @return string one of the OUTCOME_* constants
     */
    public static function classifyDetails(array $details): string
    {
        $outcome = self::classify((string)($details['status'] ?? ''));

        if ($outcome === self::OUTCOME_UNPAID && self::getCapturedAmount($details) > 0) {
            return self::OUTCOME_PAID;
        }

        return $outcome;
    }

    /**
     * Whether authenticated payment details show the payment given back in full (voided, or refunded in full)
     *
     * @param array $details
     * @return bool
     */
    public static function isGivenBack(array $details): bool
    {
        $status = (string)($details['status'] ?? '');

        if (!in_array($status, self::GIVEN_BACK_STATUSES, true)) {
            return false;
        }

        $balances = is_array($details['balances'] ?? null) ? $details['balances'] : [];
        $captured = (int)($balances['total_captured'] ?? 0);
        $refunded = (int)($balances['total_refunded'] ?? 0);

        return $status === 'Voided' ? $captured === 0 : $refunded >= $captured;
    }

    /**
     * Whether authenticated payment details prove that the payment belongs to an attempt
     *
     * - The payment carries an attempt key: it must be this attempt's key.
     * - It carries none (a request built without this module's metadata): its reference, amount and currency
     *   must be the attempt's, and it must have been requested after the attempt started.
     *
     * @param array $details
     * @param array $attempt
     * @return bool
     */
    public static function isOwnedBy(array $details, array $attempt): bool
    {
        $metadata = is_array($details['metadata'] ?? null) ? $details['metadata'] : [];
        $attemptKey = (string)($metadata[self::ATTEMPT_METADATA_KEY] ?? '');

        if ($attemptKey !== '') {
            return hash_equals((string)($attempt['idempotency_key'] ?? ''), $attemptKey);
        }

        $requestedOn = strtotime((string)($details['requested_on'] ?? '')) ?: 0;
        $startedAt = (int)($attempt['started_at_ts'] ?? 0);

        return ($attempt['reference'] ?? '') !== ''
            && ($details['reference'] ?? null) === $attempt['reference']
            && isset($attempt['amount_minor'], $details['amount'])
            && (int)$details['amount'] === (int)$attempt['amount_minor']
            && strtoupper((string)($details['currency'] ?? '')) === strtoupper((string)($attempt['currency'] ?? ''))
            && $startedAt > 0
            && $requestedOn >= $startedAt - self::OWNERSHIP_CLOCK_SKEW_SECONDS;
    }

    /**
     * Get the captured amount of authenticated payment details
     *
     * @param array $details
     * @return int
     */
    private static function getCapturedAmount(array $details): int
    {
        $balances = is_array($details['balances'] ?? null) ? $details['balances'] : [];

        return (int)($balances['total_captured'] ?? 0);
    }

    /**
     * Get the payments client for a store
     *
     * @param int|null $storeId null for the current store
     * @return PaymentsClient
     */
    private function getClient(?int $storeId): PaymentsClient
    {
        $api = $this->apiHandler->init(
            $this->storeManager->getStore($storeId)->getCode(),
            ScopeInterface::SCOPE_STORE
        );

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
