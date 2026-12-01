<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Cron;

use Magebit\CheckoutComPayment\Model\Attempt\AttemptMaintenance;
use Psr\Log\LoggerInterface;

/**
 * Re-checks Checkout.com payment attempts that still hold their cart (a bounded batch per run)
 */
class ReconcilePaymentAttempts
{
    /**
     * @param AttemptMaintenance $maintenance
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AttemptMaintenance $maintenance,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Run the background reconciliation
     *
     * @return void
     */
    public function execute(): void
    {
        $result = $this->maintenance->reconcileDue();

        if ($result !== []) {
            $this->logger->info('Checkout.com: payment attempts re-checked', ['states' => $result]);
        }
    }
}
