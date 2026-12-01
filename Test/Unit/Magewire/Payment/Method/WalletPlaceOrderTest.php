<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Magewire\Payment\Method;

use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComApplePay;
use Magebit\CheckoutComPayment\Magewire\Payment\Method\CheckoutComGooglePay;
use Magebit\CheckoutComPayment\Model\GooglePay\TransactionInfoProvider;
use Magebit\CheckoutComPayment\Model\Magewire\Payment\CheckoutComPlaceOrderService;
use Magebit\CheckoutComPayment\Test\Unit\Stub\CheckoutSessionStub;
use Magebit\CheckoutComPayment\ViewModel\Utilities;
use Magento\Framework\Exception\LocalizedException;
use Magewirephp\Magewire\Features\SupportMagentoFlashMessages\FlashMessage;
use Magento\Framework\UrlInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Payment;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The wallet components hand the redirect URL to the script instead of redirecting, so the payment sheet is
 * completed before the page navigates
 */
class WalletPlaceOrderTest extends TestCase
{
    public function testGooglePayReturnsTheRedirectUrlInsteadOfRedirecting(): void
    {
        $session = $this->createSession(CheckoutComGooglePay::METHOD_CODE, CheckoutComGooglePay::PAYMENT_TOKEN);
        $component = $this->createGooglePay($session, $this->placingService('checkout/onepage/success'));

        $this->assertSame(
            ['success' => true, 'redirectUrl' => 'https://shop.test/checkout/onepage/success'],
            $component->placeOrder()
        );
        $this->assertSame([], $component->redirects);
        $this->assertSame('success', $component->placeOrderOutcome);
        $this->assertSame('https://shop.test/checkout/onepage/success', $component->placeOrderRedirectUrl);
        $this->assertArrayNotHasKey(CheckoutComGooglePay::PAYMENT_TOKEN, $session->values);
    }

    public function testApplePayReturnsAThreeDsUrlAsItIs(): void
    {
        $session = $this->createSession(CheckoutComApplePay::METHOD_CODE, CheckoutComApplePay::PAYMENT_TOKEN);
        $component = new class(
            $session,
            $this->placingService('https://3ds.test/challenge'),
            $this->createMock(Utilities::class),
            $this->createUrl(),
            $this->createMock(LoggerInterface::class)
        ) extends CheckoutComApplePay {
            public array $redirects = [];

            public function redirect($url, $navigate = false)
            {
                $this->redirects[] = $url;
            }
        };

        $this->assertSame(
            ['success' => true, 'redirectUrl' => 'https://3ds.test/challenge'],
            $component->placeOrder()
        );
        $this->assertSame([], $component->redirects);
    }

    public function testFailureReturnsTheShoppersMessage(): void
    {
        $session = $this->createSession(CheckoutComGooglePay::METHOD_CODE, CheckoutComGooglePay::PAYMENT_TOKEN);
        $service = $this->createMock(CheckoutComPlaceOrderService::class);
        $service->method('placeOrder')->willThrowException(new LocalizedException(__('Declined')));
        $component = $this->createGooglePay($session, $service);

        $this->assertSame(['success' => false, 'message' => 'Declined'], $component->placeOrder());
        $this->assertSame('failure', $component->placeOrderOutcome);
        $this->assertSame('', $component->placeOrderRedirectUrl);
        $this->assertSame(['Declined'], $component->errors);
    }

    public function testGooglePayTransactionInfoComesFromTheServer(): void
    {
        $session = $this->createSession(CheckoutComGooglePay::METHOD_CODE, CheckoutComGooglePay::PAYMENT_TOKEN);
        $provider = $this->createMock(TransactionInfoProvider::class);
        $provider->method('get')->with($session->values['quote'])->willReturn(['totalPrice' => '10.00']);

        $component = $this->createGooglePay($session, $this->placingService('x'), $provider);

        $this->assertSame(['totalPrice' => '10.00'], $component->getTransactionInfo());
    }

    private function createGooglePay(
        CheckoutSessionStub $session,
        CheckoutComPlaceOrderService $service,
        ?TransactionInfoProvider $provider = null
    ): CheckoutComGooglePay {
        $component = new class(
            $session,
            $service,
            $this->createMock(Utilities::class),
            $this->createUrl(),
            $this->createMock(LoggerInterface::class),
            $provider ?? $this->createMock(TransactionInfoProvider::class)
        ) extends CheckoutComGooglePay {
            public array $redirects = [];
            public array $errors = [];

            public function redirect($url, $navigate = false)
            {
                $this->redirects[] = $url;
            }

            public ?FlashMessage $flash = null;

            public function dispatchErrorMessage($message): FlashMessage
            {
                $this->errors[] = (string)$message;

                return $this->flash;
            }
        };
        $component->flash = $this->createMock(FlashMessage::class);

        return $component;
    }

    private function placingService(string $redirect): CheckoutComPlaceOrderService
    {
        $service = $this->createMock(CheckoutComPlaceOrderService::class);
        $service->method('placeOrder')->willReturn(4711);
        $service->method('getRedirectUrl')->willReturn($redirect);

        return $service;
    }

    private function createSession(string $method, string $tokenKey): CheckoutSessionStub
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $quote = $this->createMock(Quote::class);
        $quote->method('getPayment')->willReturn($payment);

        return new CheckoutSessionStub(['quote' => $quote, $tokenKey => ['token' => 'x']]);
    }

    private function createUrl(): UrlInterface
    {
        $url = $this->createMock(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            fn ($path) => str_starts_with($path, 'https://') ? $path : 'https://shop.test/' . $path
        );

        return $url;
    }
}
