<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Magewire\Payment\Method;

use Magebit\CheckoutComPayment\Model\GooglePay\TransactionInfoProvider;
use Magebit\CheckoutComPayment\Model\Magewire\Payment\CheckoutComPlaceOrderService;
use Magebit\CheckoutComPayment\ViewModel\Utilities;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Magewirephp\Magewire\Component;

class CheckoutComGooglePay extends Component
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
     * Google Pay TransactionInfo of the current quote, built on the server at the end of every request
     *
     * Read by the script when the button is clicked, so the sheet opens in the click itself without a round trip
     * (which would lose the browser's user activation). Browser-writable like every public property, so it only
     * informs the script: the server checks the binding sent back with the authorization.
     *
     * @var array
     */
    public array $transactionInfo = [];

    /**
     * Binding of transactionInfo to the quote (signed quote, currency, total), sent back with the authorization
     *
     * @var array
     */
    public array $transactionBinding = [];

    /**
     * Google Pay session storage constants
     */
    public const PAYMENT_TOKEN = 'checkout_com_google_pay_token';
    public const PAYMENT_SOURCE = 'checkout_com_google_pay_source';

    /**
     * Payment method code this component places orders for
     */
    public const METHOD_CODE = 'checkoutcom_google_pay';

    /**
     * @param CheckoutSession $checkoutSession
     * @param CheckoutComPlaceOrderService $placeOrderService
     * @param Utilities $checkoutViewModel
     * @param UrlInterface $urlBuilder
     * @param LoggerInterface $logger
     * @param TransactionInfoProvider $transactionInfoProvider
     */
    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly CheckoutComPlaceOrderService $placeOrderService,
        private readonly Utilities $checkoutViewModel,
        private readonly UrlInterface $urlBuilder,
        private readonly LoggerInterface $logger,
        private readonly TransactionInfoProvider $transactionInfoProvider
    ) {
    }

    /**
     * Get the Google Pay TransactionInfo of the current quote, built from its totals on the server
     *
     * @return array
     */
    public function getTransactionInfo(): array
    {
        try {
            return $this->transactionInfoProvider->get($this->checkoutSession->getQuote());
        } catch (Throwable $e) {
            $this->logger->error('Checkout.com Google Pay: transaction info failed', ['exception' => $e]);
            return [];
        }
    }

    /**
     * Initialize component with cart details
     *
     * @return void
     */
    public function boot(): void
    {
        $this->setCartDetails();
        $this->prepareTransaction();
    }

    /**
     * Refresh the transaction info at the end of every request (after refreshes on checkout events, after
     * placeOrder()), so the script always holds the current total
     *
     * @return void
     */
    public function dehydrate(): void
    {
        $this->prepareTransaction();
    }

    /**
     * Build the transaction info and its binding from the current quote
     *
     * @return void
     */
    private function prepareTransaction(): void
    {
        try {
            $quote = $this->checkoutSession->getQuote();
            $this->transactionInfo = $this->transactionInfoProvider->get($quote);
            $this->transactionBinding = $this->transactionInfoProvider->getBinding($quote);
        } catch (Throwable $e) {
            $this->logger->error('Checkout.com Google Pay: transaction info failed', ['exception' => $e]);
            $this->transactionInfo = [];
            $this->transactionBinding = [];
        }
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
     * Set the Google Pay token with related data
     *
     * @param array $tokenData
     * @return void
     */
    public function setPaymentToken(array $tokenData): void
    {
        $this->checkoutSession->setData(self::PAYMENT_TOKEN, $tokenData);
        $this->checkoutSession->setData(self::PAYMENT_SOURCE, 'checkoutcom_google_pay');
    }

    /**
     * Place order and handle redirection
     *
     * Only places the order when the quote is paid with this wallet and a wallet token was set in this session;
     * the token is single use and is removed after the attempt. The binding the sheet was built with must still
     * match the current quote (same quote, currency and total); otherwise the shopper is asked to try again with
     * the new total and nothing is charged.
     *
     * Returns the outcome to the wallet script, which completes the payment sheet with success only when the
     * order was placed, and only then navigates to the returned URL. The component never redirects itself:
     * Magewire applies a redirect effect before it resolves the method's promise, which could navigate away
     * before the sheet is completed. A failure is also shown to the shopper as an error message.
     *
     * @param array $binding the transactionBinding the payment sheet was built with
     * @return array{success: bool, redirectUrl?: string, message?: string, retry?: bool}
     */
    public function placeOrder(array $binding = []): array
    {
        $this->placeOrderOutcome = 'failure';
        $this->placeOrderRedirectUrl = '';
        $quote = $this->checkoutSession->getQuote();

        if ($quote->getPayment()->getMethod() !== self::METHOD_CODE
            || empty($this->checkoutSession->getData(self::PAYMENT_TOKEN))
        ) {
            $this->dispatchErrorMessage(__('Please select Google Pay and authorize the payment again.'));
            return ['success' => false];
        }

        if (!$this->transactionInfoProvider->matchesBinding($quote, $binding)) {
            /** @noinspection PhpUndefinedMethodInspection */
            $this->checkoutSession->unsetData(self::PAYMENT_TOKEN);
            $message = __('Your order total changed. Please close Google Pay, check the new total and try again.');
            $this->dispatchErrorMessage($message);

            return ['success' => false, 'retry' => true, 'message' => (string)$message];
        }

        try {
            $orderId = $this->placeOrderService->placeOrder($quote);
        } catch (LocalizedException $e) {
            $this->dispatchErrorMessage($e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            $this->logger->error('Checkout.com Google Pay: place order failed', ['exception' => $e]);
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
