<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Plugin\Webhook;

use CheckoutCom\Magento2\Controller\Webhook\Callback;
use CheckoutCom\Magento2\Gateway\Config\Config;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptReconciler;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magebit\CheckoutComPayment\Plugin\Webhook\ReconcilePaymentAttemptPlugin;
use Magebit\CheckoutComPayment\Test\Unit\Stub\InMemoryAttemptStore;
use Magento\Framework\App\Request\Http;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ReconcilePaymentAttemptPluginTest extends TestCase
{
    public function testReconcilesTheOpenAttemptOfAnAuthenticatedWebhook(): void
    {
        $store = new InMemoryAttemptStore();
        $attempt = $store->add(['state' => AttemptStore::STATE_REVERSAL_PENDING, 'payment_id' => 'pay_1']);

        $reconciler = $this->createMock(AttemptReconciler::class);
        $reconciler->expects($this->once())->method('reconcile')->with($attempt, false, null, 'pay_1');

        $result = new \stdClass();
        $this->assertSame(
            $result,
            $this->createPlugin($store, $reconciler, true)
                ->afterExecute($this->createCallback(['type' => 'payment_voided', 'data' => ['id' => 'pay_1']]), $result)
        );
    }

    public function testMatchesAnAttemptWithALostResponseByTheAttemptKeyInTheMetadata(): void
    {
        $store = new InMemoryAttemptStore();
        $attempt = $store->add(['state' => AttemptStore::STATE_REQUESTED, 'payment_id' => null]);

        $reconciler = $this->createMock(AttemptReconciler::class);
        // The webhook's payment id is only a candidate: the reconciler verifies it from the payment's details
        $reconciler->expects($this->once())->method('reconcile')->with($attempt, false, null, 'pay_9');

        $this->createPlugin($store, $reconciler, true)->afterExecute($this->createCallback([
            'type' => 'payment_approved',
            'data' => ['id' => 'pay_9', 'metadata' => ['magebit_attempt' => 'key-1']],
        ]), null);
    }

    public function testIgnoresUnauthenticatedOrUnknownPayments(): void
    {
        $store = new InMemoryAttemptStore();
        $store->add(['state' => AttemptStore::STATE_PLACED, 'payment_id' => 'pay_1']);

        $reconciler = $this->createMock(AttemptReconciler::class);
        $reconciler->expects($this->never())->method('reconcile');

        $payload = ['type' => 'payment_captured', 'data' => ['id' => 'pay_1']];
        $this->createPlugin($store, $reconciler, false)->afterExecute($this->createCallback($payload), null);

        $payload['data']['id'] = 'pay_2';
        $this->createPlugin($store, $reconciler, true)->afterExecute($this->createCallback($payload), null);
    }

    public function testNeverChangesTheGatewaysAnswer(): void
    {
        $store = new InMemoryAttemptStore();
        $store->add(['state' => AttemptStore::STATE_PLACED, 'payment_id' => 'pay_1']);
        $reconciler = $this->createMock(AttemptReconciler::class);
        $reconciler->method('reconcile')->willThrowException(new \RuntimeException('db down'));

        $result = new \stdClass();
        $this->assertSame($result, $this->createPlugin($store, $reconciler, true)->afterExecute(
            $this->createCallback(['type' => 'payment_captured', 'data' => ['id' => 'pay_1']]),
            $result
        ));
    }

    private function createPlugin(
        InMemoryAttemptStore $store,
        AttemptReconciler $reconciler,
        bool $isAuthenticated
    ): ReconcilePaymentAttemptPlugin {
        $config = $this->createMock(Config::class);
        $config->method('isValidAuth')->with('psk')->willReturn($isAuthenticated);

        return new ReconcilePaymentAttemptPlugin($config, $store, $reconciler, $this->createMock(LoggerInterface::class));
    }

    private function createCallback(array $payload): Callback
    {
        $request = $this->createMock(Http::class);
        $request->method('getContent')->willReturn(json_encode($payload));

        $callback = $this->createMock(Callback::class);
        $callback->method('getRequest')->willReturn($request);

        return $callback;
    }
}
