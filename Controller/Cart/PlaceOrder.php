<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Controller\Cart;

use Psr\Log\LoggerInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Framework\UrlInterface;
use Magebit\CheckoutComPayment\Model\ApplePay\ExpressAvailability;
use Magebit\CheckoutComPayment\Model\Magewire\Payment\CheckoutComPlaceOrderService;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComApplePay;

class PlaceOrder implements HttpPostActionInterface
{
    /**
     * Payment methods this express endpoint places orders for
     */
    private const ALLOWED_METHODS = [
        'checkoutcom_apple_pay',
    ];

    /**
     * @param RequestInterface $request
     * @param JsonFactory $jsonFactory
     * @param CheckoutSession $checkoutSession
     * @param CheckoutComPlaceOrderService $placeOrderService
     * @param JsonSerializer $jsonSerializer
     * @param LoggerInterface $logger
     * @param UrlInterface $urlBuilder
     * @param ExpressAvailability $expressAvailability
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly JsonFactory $jsonFactory,
        private readonly CheckoutSession $checkoutSession,
        private readonly CheckoutComPlaceOrderService $placeOrderService,
        private readonly JsonSerializer $jsonSerializer,
        private readonly LoggerInterface $logger,
        private readonly UrlInterface $urlBuilder,
        private readonly ExpressAvailability $expressAvailability,
    ) {
    }

    /**
     * Execute the place order action from cart
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->jsonFactory->create();

        try {
            // Get the payment data from the request
            $methodId = $this->request->getParam('methodId');
            $cardToken = $this->request->getParam('cardToken');
            $source = $this->request->getParam('source');

            // Validate required parameters
            if (empty($methodId) || empty($cardToken) || empty($source)) {
                throw new LocalizedException(__('Missing required payment parameters.'));
            }

            // Only the express wallet methods may be placed through this endpoint
            if (!is_string($methodId) || !in_array($methodId, self::ALLOWED_METHODS, true)) {
                throw new LocalizedException(__('The selected payment method is not available.'));
            }

            // Parse the card token if it's a JSON string
            $tokenData = is_string($cardToken) ? $this->jsonSerializer->unserialize($cardToken) : $cardToken;
            if (!is_array($tokenData) || empty($tokenData)) {
                throw new LocalizedException(__('Missing required payment parameters.'));
            }

            // Apple Pay must be available for the express buttons (not necessarily on the checkout page)
            $quote = $this->checkoutSession->getQuote();
            if (!$this->expressAvailability->isAvailable($quote)) {
                throw new LocalizedException(__('The requested Payment Method is not available.'));
            }

            // Not importData(): the method's isAvailable() also requires Apple Pay on the checkout page
            $quote->getPayment()->setMethod($methodId);

            // Store the payment token in the session (same as checkout flow)
            /** @noinspection PhpUndefinedMethodInspection */
            $this->checkoutSession->setData(CheckoutComApplePay::PAYMENT_TOKEN, $tokenData);
            /** @noinspection PhpUndefinedMethodInspection */
            $this->checkoutSession->setData(CheckoutComApplePay::PAYMENT_SOURCE, $methodId);

            // Place the order using the same service as checkout; a failure is thrown with the shopper's message
            try {
                $orderId = $this->placeOrderService->placeOrder($quote);
            } finally {
                // A wallet token is single use: never leave it for a later request
                /** @noinspection PhpUndefinedMethodInspection */
                $this->checkoutSession->unsetData(CheckoutComApplePay::PAYMENT_TOKEN);
            }

            return $result->setData([
                'success' => true,
                'orderId' => $orderId,
                'redirectUrl' => $this->urlBuilder->getUrl($this->placeOrderService->getRedirectUrl($quote, $orderId))
            ]);
        } catch (LocalizedException $e) {
            $this->logger->error('Express payment - ' . $e->getMessage());
            return $result->setData([
                'success' => false,
                'error' => $e->getMessage()
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Express payment - Exception: ' . $e->getMessage());
            return $result->setData([
                'success' => false,
                'error' => __('An error occurred while processing your payment.')
            ]);
        }
    }
}
