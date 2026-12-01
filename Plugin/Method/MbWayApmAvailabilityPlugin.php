<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Plugin\Method;

use CheckoutCom\Magento2\Model\Methods\AlternativePaymentMethod;
use Magebit\CheckoutComPayment\Model\Apm\MbWayAvailability;
use Magento\Backend\Model\Auth\Session as BackendAuthSession;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Quote\Api\Data\CartInterface;

/**
 * Makes the APM method available when MB WAY is its only eligible APM
 *
 * AlternativePaymentMethod::isAvailable() counts the enabled APMs of the gateway's legacy list (etc/apm.xml), which
 * has no MB WAY (checkoutcom/magento2 offers it only through Flow), so a store whose only APM is MB WAY never saw
 * the method. When the gateway answers false, the gateway's other conditions are checked again here (module active,
 * method active, the payment_method_is_active event, no admin session) and MB WAY's own eligibility replaces the
 * legacy count.
 */
class MbWayApmAvailabilityPlugin
{
    /**
     * @param MbWayAvailability $mbWayAvailability
     * @param CheckoutSession $checkoutSession
     * @param BackendAuthSession $backendAuthSession
     * @param EventManager $eventManager
     * @param DataObjectFactory $dataObjectFactory
     */
    public function __construct(
        private readonly MbWayAvailability $mbWayAvailability,
        private readonly CheckoutSession $checkoutSession,
        private readonly BackendAuthSession $backendAuthSession,
        private readonly EventManager $eventManager,
        private readonly DataObjectFactory $dataObjectFactory
    ) {
    }

    /**
     * Offer the APM method for an MB WAY-eligible quote
     *
     * @param AlternativePaymentMethod $subject
     * @param bool $result
     * @param CartInterface|null $quote
     * @return bool
     */
    public function afterIsAvailable(AlternativePaymentMethod $subject, $result, ?CartInterface $quote = null): bool
    {
        if ($result) {
            return true;
        }

        $quote = $quote ?? $this->checkoutSession->getQuote();

        if (!$subject->isModuleActive()
            || !$subject->isActive($quote->getStoreId())
            || $this->backendAuthSession->isLoggedIn()
            || !$this->mbWayAvailability->isAvailable($quote)
        ) {
            return false;
        }

        // The rest of AbstractMethod::isAvailable(): observers may still switch the method off
        $checkResult = $this->dataObjectFactory->create();
        $checkResult->setData('is_available', true);
        $this->eventManager->dispatch('payment_method_is_active', [
            'result' => $checkResult,
            'method_instance' => $subject,
            'quote' => $quote,
        ]);

        return (bool)$checkResult->getData('is_available');
    }
}
