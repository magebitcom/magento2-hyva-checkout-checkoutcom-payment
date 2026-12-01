<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Plugin\Service;

use CheckoutCom\Magento2\Model\Service\ApiHandlerService;
use Magebit\CheckoutComPayment\Model\Attempt\AttemptContext;
use Magebit\CheckoutComPayment\Plugin\Service\AttemptMetadataPlugin;
use PHPUnit\Framework\TestCase;

class AttemptMetadataPluginTest extends TestCase
{
    public function testAddsTheAttemptKeyOnlyWhileTheAttemptsPaymentRequestIsBuilt(): void
    {
        $context = new AttemptContext();
        $plugin = new AttemptMetadataPlugin($context);
        $subject = $this->createMock(ApiHandlerService::class);
        $base = ['udf5' => '{}'];

        $this->assertSame($base, $plugin->afterGetBaseMetadata($subject, $base));

        $inside = $context->run('mbcko-7-abc', fn () => $plugin->afterGetBaseMetadata($subject, $base));

        $this->assertSame(['udf5' => '{}', 'magebit_attempt' => 'mbcko-7-abc'], $inside);
        $this->assertSame($base, $plugin->afterGetBaseMetadata($subject, $base));
    }
}
