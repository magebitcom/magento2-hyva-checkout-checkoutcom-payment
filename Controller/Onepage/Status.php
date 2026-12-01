<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Controller\Onepage;

use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComMBWayStatus;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;

class Status implements HttpGetActionInterface
{
    /**
     * @param PageFactory $resultPageFactory
     * @param RedirectFactory $resultRedirectFactory
     * @param CheckoutSession $checkoutSession
     */
    public function __construct(
        private readonly PageFactory $resultPageFactory,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly CheckoutSession $checkoutSession
    ) {
    }

    /**
     * Show payment status page, only for the order placed in this checkout session
     *
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        $order = $this->checkoutSession->getLastRealOrder();
        $payment = $order->getEntityId() ? $order->getPayment() : null;

        if (!$payment || $payment->getMethod() !== CheckoutComMBWayStatus::METHOD_CODE) {
            return $this->resultRedirectFactory->create()->setPath('checkout/cart');
        }

        return $this->resultPageFactory->create();
    }
}
