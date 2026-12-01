<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Controller\Onepage;

use Magebit\CheckoutComPayment\Model\Order\MbWayOrderResolver;
use Magebit\CheckoutComPayment\Model\Session\PaymentAttempt;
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
     * @param MbWayOrderResolver $orderResolver
     * @param PaymentAttempt $paymentAttempt
     */
    public function __construct(
        private readonly PageFactory $resultPageFactory,
        private readonly RedirectFactory $resultRedirectFactory,
        private readonly MbWayOrderResolver $orderResolver,
        private readonly PaymentAttempt $paymentAttempt
    ) {
    }

    /**
     * Show payment status page, only for the MB WAY order placed in this checkout session
     *
     * The page is also shown when that order is already gone but the session still holds its payment attempt,
     * so the status component can tell the shopper the payment did not complete.
     *
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        if ($this->orderResolver->resolve() === null && $this->paymentAttempt->getMbWayAttempt() === null) {
            return $this->resultRedirectFactory->create()->setPath('checkout/cart');
        }

        return $this->resultPageFactory->create();
    }
}
