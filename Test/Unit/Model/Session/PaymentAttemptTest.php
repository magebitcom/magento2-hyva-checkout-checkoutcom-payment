<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Session;

use Magebit\CheckoutComPayment\Model\Attempt\AttemptStore;
use Magebit\CheckoutComPayment\Model\Session\PaymentAttempt;
use Magebit\CheckoutComPayment\Test\Unit\Stub\CheckoutSessionStub;
use Magebit\CheckoutComPayment\Test\Unit\Stub\InMemoryAttemptStore;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class PaymentAttemptTest extends TestCase
{
    private CheckoutSessionStub $session;
    private InMemoryAttemptStore $store;
    private PaymentAttempt $paymentAttempt;

    protected function setUp(): void
    {
        $this->session = new CheckoutSessionStub(['last_order_id' => 42]);
        $this->store = new InMemoryAttemptStore();

        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $this->paymentAttempt = new PaymentAttempt($this->session, $this->store, $storeManager);
    }

    public function testForgetsOnlyTheAttemptItIsAskedAbout(): void
    {
        $this->paymentAttempt->remember(2);

        // An older attempt concluding must not clear the newer one
        $this->paymentAttempt->forget(1);
        $this->assertSame(2, $this->paymentAttempt->getId());

        $this->paymentAttempt->forget(2);
        $this->assertSame(0, $this->paymentAttempt->getId());
    }

    public function testFindsTheMbWayAttemptOfTheSessionsLastOrderOnly(): void
    {
        $attempt = $this->store->add(['order_id' => 42, 'source' => 'mbway']);
        $this->paymentAttempt->remember($attempt['attempt_id']);

        $this->assertSame($attempt['attempt_id'], $this->paymentAttempt->getMbWayAttempt()['attempt_id']);

        $this->session->values['last_order_id'] = 43;
        $this->assertNull($this->paymentAttempt->getMbWayAttempt());

        $card = $this->store->add(['order_id' => 43, 'source' => null, 'state' => AttemptStore::STATE_COMPLETED]);
        $this->paymentAttempt->remember($card['attempt_id']);
        $this->assertNull($this->paymentAttempt->getMbWayAttempt());
    }
}
