<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Magewire\Payment\Method;

use Hyva\Checkout\Model\Magewire\Component\EvaluationInterface;
use Hyva\Checkout\Model\Magewire\Component\EvaluationResultFactory;
use Hyva\Checkout\Model\Magewire\Component\EvaluationResultInterface;
use Magebit\CheckoutComPayment\Model\Apm\ApmDataValidator;
use Magebit\CheckoutComPayment\Model\Apm\MbWayAvailability;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magewirephp\Magewire\Component\Form;
use Rakit\Validation\Validator;

class CheckoutComApm extends Form implements EvaluationInterface
{
    /**
     * @var string
     */
    public string $selectedMethod = '';

    /**
     * @var string
     */
    public string $mbwayCountryCode = '';

    /**
     * @var string
     */
    public string $mbwayPhoneNumber = '';

    /**
     * @var array
     */
    public array $apmData = [];
    public const SELECTED_APM = 'checkoutcom_selected_apm';
    public const APM_DATA = 'checkoutcom_apm_data';

    /**
     * Fields each alternative payment method may store, with the format each value must match
     */
    public const APM_FIELDS = ApmDataValidator::REQUIRED_FIELDS;

    /**
     * @var string[]
     */
    protected $loader = [
        'selectedMethod' => 'Updating payment method',
        'mbwayCountryCode' => 'Updating country code',
        'mbwayPhoneNumber' => 'Updating phone number',
    ];

    /**
     * @param Validator $validator
     * @param CheckoutSession $checkoutSession
     * @param ApmDataValidator $apmDataValidator
     * @param MbWayAvailability $mbWayAvailability
     */
    public function __construct(
        Validator $validator,
        private readonly CheckoutSession $checkoutSession,
        private readonly ApmDataValidator $apmDataValidator,
        private readonly MbWayAvailability $mbWayAvailability,
    ) {
        parent::__construct($validator);
    }

    /**
     * Initialize component with existing session data if available
     *
     * @return void
     */
    public function mount(): void
    {
        $this->selectedMethod = $this->checkoutSession->getData(self::SELECTED_APM) ?: '';
        $apmData = $this->checkoutSession->getData(self::APM_DATA) ?: [];

        if (isset($apmData['mbway'])) {
            $this->mbwayCountryCode = $apmData['mbway']['country_code'] ?? '';
            $this->mbwayPhoneNumber = $apmData['mbway']['number'] ?? '';
        }
    }

    /**
     * When APM method is selected
     *
     * @param string $method
     * @return void
     */
    public function selectMethod(string $method): void
    {
        if (!array_key_exists($method, $this->getAvailableApmMethods())) {
            $this->dispatchErrorMessage(__('You need to select a payment method.'));
            return;
        }

        $this->selectedMethod = $method;
        $this->checkoutSession->setData(self::SELECTED_APM, $method);
    }

    /**
     * Update MB WAY country code in session when changed
     *
     * @param string $value
     * @return string
     */
    public function updatedMbwayCountryCode(string $value): string
    {
        $this->updateApmData('mbway', 'country_code', $value);
        return $value;
    }

    /**
     * Update MB WAY phone number in session when changed
     *
     * @param string $value
     * @return string
     */
    public function updatedMbwayPhoneNumber(string $value): string
    {
        $this->updateApmData('mbway', 'number', $value);
        return $value;
    }

    /**
     * Update APM data in session
     *
     * Only the known fields of a known method are stored, and only when the value is empty or matches the
     * field's format, so browser input never adds other keys to the payment request.
     *
     * @param string $method
     * @param string $key
     * @param string $value
     * @return void
     */
    private function updateApmData(string $method, string $key, string $value): void
    {
        $pattern = self::APM_FIELDS[$method][$key] ?? null;

        if ($pattern === null || ($value !== '' && !preg_match($pattern, $value))) {
            return;
        }

        $apmData = $this->checkoutSession->getData(self::APM_DATA) ?: [];

        if (!isset($apmData[$method])) {
            $apmData[$method] = [];
        }

        $apmData[$method][$key] = $value;
        $this->checkoutSession->setData(self::APM_DATA, $apmData);
    }

    /**
     * Get the APMs available for the current quote
     *
     * @return string[]
     */
    public function getAvailableApmMethods(): array
    {
        $methods = [];

        if ($this->mbWayAvailability->isAvailable($this->checkoutSession->getQuote())) {
            $methods['mbway'] = 'MB WAY';
        }

        // other APMs would be listed here
        return $methods;
    }

    /**
     * Check if data is valid
     *
     * @param EvaluationResultFactory $resultFactory
     * @return EvaluationResultInterface
     */
    public function evaluateCompletion(EvaluationResultFactory $resultFactory): EvaluationResultInterface
    {
        if (empty($this->selectedMethod)
            || !array_key_exists($this->selectedMethod, $this->getAvailableApmMethods())
        ) {
            return $resultFactory->createErrorMessageEvent()
                ->withCustomEvent('payment:method:error')
                ->withMessage('You need to select a payment method.');
        }

        if ($this->selectedMethod === 'mbway') {
            // Same rules the place-order service applies to the data it sends to Checkout.com
            $error = $this->apmDataValidator->validate('mbway', [
                'country_code' => $this->mbwayCountryCode,
                'number' => $this->mbwayPhoneNumber,
            ]);

            if ($error !== null) {
                return $resultFactory->createErrorMessageEvent()
                    ->withCustomEvent('payment:method:error')
                    ->withMessage((string)$error);
            }
        }

        return $resultFactory->createSuccess();
    }

    /**
     * Validate Portuguese phone number
     *
     * @param $phoneNumber
     * @return bool
     */
    public function isNumberValid($phoneNumber): bool
    {
        return $this->apmDataValidator->isPortuguesePhoneNumber((string)$phoneNumber);
    }
}
