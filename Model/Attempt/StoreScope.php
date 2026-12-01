<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Attempt;

use Magento\Framework\App\Area;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Runs reconciliation work in the attempt's own store
 *
 * The gateway's order handling (failed-payment action, payment mode) reads its configuration from the current store;
 * a webhook, cron run or console command may run in another store. Gateway API calls are additionally initialised
 * with the attempt's store explicitly (GatewayPayments, PaymentReversal).
 */
class StoreScope
{
    /**
     * @param Emulation $emulation
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Emulation $emulation,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Run a callable with the given store as the current store
     *
     * @param int $storeId
     * @param callable $callable
     * @return mixed the callable's result
     */
    public function run(int $storeId, callable $callable): mixed
    {
        if ($storeId <= 0 || (int)$this->storeManager->getStore()->getId() === $storeId) {
            return $callable();
        }

        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);

        try {
            return $callable();
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }
}
