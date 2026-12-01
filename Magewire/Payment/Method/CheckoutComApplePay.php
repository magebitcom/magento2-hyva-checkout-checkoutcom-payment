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
use Magento\Framework\UrlInterface;
use Psr\Log\LoggerInterface;
use Throwable;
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
     * Outcome of the last placeOrder() call: 'success' or 'failure'
     *
     * Lets the wallet script complete the payment sheet on Magewire versions that do not return method results.
     * Written by the server on every placeOrder() call; it only ever informs the script, never the server.
     *
     * @var string
     */
    public string $placeOrderOutcome = '';

    /**
     * Absolute URL the wallet script navigates to once the payment sheet is completed, after a placed order
     *
     * Set by the server with the outcome; like placeOrderOutcome it only informs the script.
     *
     * @var string
     */
    public string $placeOrderRedirectUrl = '';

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
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly CheckoutComPlaceOrderService $placeOrderService,
        private readonly Utilities $checkoutViewModel,
        private readonly UrlInterface $urlBuilder,
        private readonly LoggerInterface $logger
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
     * Returns the outcome to the wallet script, which completes the payment sheet with success only when the
     * order was placed, and only then navigates to the returned URL. The component never redirects itself:
     * Magewire applies a redirect effect before it resolves the method's promise, which could navigate away
     * before the sheet is completed. A failure is also shown to the shopper as an error message.
     *
     * @return array{success: bool, redirectUrl?: string, message?: string}
     */
    public function placeOrder(): array
    {
        $this->placeOrderOutcome = 'failure';
        $this->placeOrderRedirectUrl = '';
        $quote = $this->checkoutSession->getQuote();

        if ($quote->getPayment()->getMethod() !== self::METHOD_CODE
            || empty($this->checkoutSession->getData(self::PAYMENT_TOKEN))
        ) {
            $this->dispatchErrorMessage(__('Please select Apple Pay and authorize the payment again.'));
            return ['success' => false];
        }

        try {
            $orderId = $this->placeOrderService->placeOrder($quote);
        } catch (LocalizedException $e) {
            $this->dispatchErrorMessage($e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            $this->logger->error('Checkout.com Apple Pay: place order failed', ['exception' => $e]);
            $this->dispatchErrorMessage(__('Something went wrong while processing your order. Please try again.'));
            return ['success' => false];
        } finally {
            /** @noinspection PhpUndefinedMethodInspection */
            $this->checkoutSession->unsetData(self::PAYMENT_TOKEN);
        }

        // A route path becomes an absolute URL; an absolute URL (e.g. 3-D Secure) is returned as it is
        $this->placeOrderRedirectUrl = $this->urlBuilder->getUrl(
            $this->placeOrderService->getRedirectUrl($quote, $orderId)
        );
        $this->placeOrderOutcome = 'success';

        return ['success' => true, 'redirectUrl' => $this->placeOrderRedirectUrl];
    }
}
