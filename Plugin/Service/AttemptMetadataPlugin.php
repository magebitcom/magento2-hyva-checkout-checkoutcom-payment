<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Plugin\Service;

use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptContext;
use Magebit\CheckoutComPayment\Model\Attempt\GatewayPayments;

/**
 * Adds the attempt key to the metadata of payment requests the gateway's method classes build
 *
 * The card, vault, Apple Pay and Google Pay method classes of checkoutcom/magento2 merge
 * ApiHandlerService::getBaseMetadata() into the request's metadata; while this module's place-order service sends
 * one of those requests (AttemptContext), the attempt key is added as `magebit_attempt`. A payment found later by
 * reference or in a webhook can then be matched to its attempt exactly.
 */
class AttemptMetadataPlugin
{
    /**
     * @param AttemptContext $attemptContext
     */
    public function __construct(
        private readonly AttemptContext $attemptContext
    ) {
    }

    /**
     * Add the current attempt key to the base metadata
     *
     * @param ApiHandlerService $subject
     * @param array $result
     * @return array
     */
    public function afterGetBaseMetadata(ApiHandlerService $subject, array $result): array
    {
        $attemptKey = $this->attemptContext->getAttemptKey();

        if ($attemptKey !== null) {
            $result[GatewayPayments::ATTEMPT_METADATA_KEY] = $attemptKey;
        }

        return $result;
    }
}
