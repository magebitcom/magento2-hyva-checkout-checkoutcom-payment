<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Payment;

use CheckoutCom\Magento2\Helper\Utilities;
use CheckoutCom\Magento2\Model\Service\QuoteHandlerService;
use Magebit\CheckoutComPayment\Model\Payment\GatewayAmount;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\TestCase;

class GatewayAmountTest extends TestCase
{
    /**
     * @dataProvider amounts
     */
    public function testConvertsToIntegerMinorUnits(float $amount, string $multiplier, int $expected): void
    {
        // As the gateway does it: formatDecimals() then amountToGateway() with float arithmetic
        $quoteHandler = $this->createMock(QuoteHandlerService::class);
        $quoteHandler->method('amountToGateway')->willReturnCallback(fn (float $value) => match ($multiplier) {
            'x1' => $value,
            'x1000' => $value * 1000,
            default => $value * 100,
        });
        $utilities = $this->createMock(Utilities::class);
        $utilities->method('formatDecimals')->willReturnCallback(fn ($value) => round($value * 100) / 100);

        $result = (new GatewayAmount($quoteHandler, $utilities))->toMinorUnits($amount, $this->createMock(Quote::class));

        $this->assertSame($expected, $result);
    }

    public static function amounts(): array
    {
        return [
            '10.03 (1002.9999999999999 as a float)' => [10.03, 'x100', 1003],
            '0.10' => [0.10, 'x100', 10],
            '1234.56' => [1234.56, 'x100', 123456],
            '19.99' => [19.99, 'x100', 1999],
            'zero-decimal currency' => [1500.0, 'x1', 1500],
            'three-decimal currency' => [12.34, 'x1000', 12340],
        ];
    }

    public function testTheGatewaysOwnConversionIsNotAnInteger(): void
    {
        // The reason for this class: what the gateway's conversion yields for 10.03
        $this->assertNotSame(1003.0, (round(10.03 * 100) / 100) * 100);
    }
}
