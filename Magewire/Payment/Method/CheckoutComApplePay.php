<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Magewire\Payment\Method;

use Magebit\CheckoutComPayment\Model\Magewire\Payment\CheckoutComPlaceOrderService;
use Magebit\CheckoutComPayment\ViewModel\Utilities;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magewirephp\Magewire\Component;

class CheckoutComApplePay extends Component
{
    /**
     * Define component's listeners for checkout events
     *
     * @var array
     */
    protected $listeners = [
        'shipping_method_selected' => 'refresh',
        'coupon_code_applied' => 'refresh',
        'coupon_code_revoked' => 'refresh',
    ];

    /**
     * @var float
     */
    public float $amount = 0.0;

    /**
     * Apple Pay session storage constants
     */
    public const PAYMENT_TOKEN = 'checkout_com_apple_pay_token';
    public const PAYMENT_SOURCE = 'checkout_com_apple_pay_source';

    /**
     * Payment method code this component places orders for
     */
    public const METHOD_CODE = 'checkoutcom_apple_pay';

    /**
     * @param CheckoutSession $checkoutSession
     * @param CheckoutComPlaceOrderService $placeOrderService
     * @param Utilities $checkoutViewModel
     * @param UrlInterface $urlBuilder
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly CheckoutComPlaceOrderService $placeOrderService,
        private readonly Utilities $checkoutViewModel,
        private readonly UrlInterface $urlBuilder
    ) {
    }

    /**
     * Initialize component with cart details
     *
     * @return void
     */
    public function boot(): void
    {
        $this->setCartDetails();
    }

    /**
     * Set all cart details needed for placing order
     *
     * @return void
     */
    protected function setCartDetails(): void
    {
        $this->amount = $this->checkoutViewModel->getTotal();
    }

    /**
     * Set the Apple Pay token with related data
     *
     * @param array $tokenData
     * @return void
     */
    public function setPaymentToken(array $tokenData): void
    {
        $this->checkoutSession->setData(self::PAYMENT_TOKEN, $tokenData);
        $this->checkoutSession->setData(self::PAYMENT_SOURCE, 'checkoutcom_apple_pay');
    }

    /**
     * Place order and handle redirection
     *
     * Only places the order when the quote is paid with this wallet and a wallet token was set in this session;
     * the token is single use and is removed after the attempt.
     *
     * @throws NoSuchEntityException
     * @throws LocalizedException
     * @return void
     */
    public function placeOrder(): void
    {
        $quote = $this->checkoutSession->getQuote();

        if ($quote->getPayment()->getMethod() !== self::METHOD_CODE
            || empty($this->checkoutSession->getData(self::PAYMENT_TOKEN))
        ) {
            $this->dispatchErrorMessage(__('Please select Apple Pay and authorize the payment again.'));
            return;
        }

        try {
            $orderId = $this->placeOrderService->placeOrder($quote);
        } finally {
            /** @noinspection PhpUndefinedMethodInspection */
            $this->checkoutSession->unsetData(self::PAYMENT_TOKEN);
        }

        if ($orderId) {
            // Magewire redirects the browser to the URL as given: turn a route path into an absolute URL
            $redirectUrl = $this->placeOrderService->getRedirectUrl($quote, $orderId);
            $this->redirect($this->urlBuilder->getUrl($redirectUrl));
        }
    }
}
