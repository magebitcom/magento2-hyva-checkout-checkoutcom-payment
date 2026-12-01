<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Model\Apm;

use Magebit\CheckoutComPayment\Model\Apm\ApmDataValidator;
use Magebit\CheckoutComPayment\ViewModel\MbWay;
use PHPUnit\Framework\TestCase;

class ApmDataValidatorTest extends TestCase
{
    /**
     * @dataProvider mbWayProvider
     */
    public function testMbWayFields(array $fields, bool $phoneValidation, ?string $expectedError): void
    {
        $config = $this->createMock(MbWay::class);
        $config->method('isPhoneValidationEnabled')->willReturn($phoneValidation);

        $error = (new ApmDataValidator($config))->validate('mbway', $fields);

        $this->assertSame($expectedError, $error === null ? null : (string)$error);
    }

    public static function mbWayProvider(): array
    {
        $missing = 'Please complete all required fields for MB WAY payment.';
        $format = 'Please enter a valid country code and phone number using digits only.';
        $portuguese = 'Please enter a valid phone number. It should be 9 digits and start with 9.';

        return [
            'valid' => [['country_code' => '351', 'number' => '912345678'], false, null],
            'valid, Portuguese check on' => [['country_code' => '351', 'number' => '912345678'], true, null],
            'number missing' => [['country_code' => '351'], false, $missing],
            'country code missing' => [['number' => '912345678'], false, $missing],
            'empty number' => [['country_code' => '351', 'number' => ''], false, $missing],
            'not a string' => [['country_code' => 351, 'number' => '912345678'], false, $missing],
            'letters' => [['country_code' => '351', 'number' => '91234567a'], false, $format],
            'plus sign' => [['country_code' => '+351', 'number' => '912345678'], false, $format],
            'country code too long' => [['country_code' => '3511', 'number' => '912345678'], false, $format],
            'number too long' => [['country_code' => '351', 'number' => '1234567890123456'], false, $format],
            'trailing newline in number' => [['country_code' => '351', 'number' => "912345678\n"], false, $format],
            'trailing newline in country code' => [['country_code' => "351\n", 'number' => '912345678'], false, $format],
            'not Portuguese, check on' => [['country_code' => '351', 'number' => '812345678'], true, $portuguese],
            'not Portuguese, check off' => [['country_code' => '351', 'number' => '812345678'], false, null],
        ];
    }

    public function testUnknownMethod(): void
    {
        $error = (new ApmDataValidator($this->createMock(MbWay::class)))->validate('sepa', []);

        $this->assertSame('You need to select a payment method.', (string)$error);
    }
}
