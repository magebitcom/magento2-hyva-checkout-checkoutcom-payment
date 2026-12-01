<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Apm;

use Magebit\CheckoutComPayment\ViewModel\MbWay as MbWayConfig;
use Magento\Framework\Phrase;

/**
 * Validates the fields of an alternative payment method
 *
 * Used by the APM component (to evaluate the step) and by the place-order service (on the exact data sent
 * to Checkout.com), so both apply the same rules.
 */
class ApmDataValidator
{
    /**
     * Fields each alternative payment method requires, with the format each value must match
     */
    public const REQUIRED_FIELDS = [
        'mbway' => [
            'country_code' => '/\A\d{1,3}\z/',
            'number' => '/\A\d{1,15}\z/',
        ],
    ];

    /**
     * @param MbWayConfig $mbWayConfig
     */
    public function __construct(
        private readonly MbWayConfig $mbWayConfig
    ) {
    }

    /**
     * Validate the fields of an alternative payment method
     *
     * @param string $source APM source, e.g. mbway
     * @param array $fields field values keyed by field name
     * @return Phrase|null the error to show, or null when the fields are valid
     */
    public function validate(string $source, array $fields): ?Phrase
    {
        if (!isset(self::REQUIRED_FIELDS[$source])) {
            return __('You need to select a payment method.');
        }

        foreach (array_keys(self::REQUIRED_FIELDS[$source]) as $field) {
            if (!is_string($fields[$field] ?? null) || $fields[$field] === '') {
                return $source === 'mbway'
                    ? __('Please complete all required fields for MB WAY payment.')
                    : __('Please complete all required payment fields.');
            }
        }

        foreach (self::REQUIRED_FIELDS[$source] as $field => $pattern) {
            if (!preg_match($pattern, $fields[$field])) {
                return __('Please enter a valid country code and phone number using digits only.');
            }
        }

        if ($source === 'mbway'
            && $this->mbWayConfig->isPhoneValidationEnabled()
            && !$this->isPortuguesePhoneNumber($fields['number'])
        ) {
            return __('Please enter a valid phone number. It should be 9 digits and start with 9.');
        }

        return null;
    }

    /**
     * Check the format of a Portuguese mobile phone number
     *
     * @param string $phoneNumber
     * @return bool
     */
    public function isPortuguesePhoneNumber(string $phoneNumber): bool
    {
        return strlen($phoneNumber) === 9 && str_starts_with($phoneNumber, '9');
    }
}
