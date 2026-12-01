<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Attempt;

use Magento\Framework\Exception\LocalizedException;

/**
 * The place-order request no longer owns its attempt: its lease ran out and another request acted on the attempt
 */
class AttemptLeaseLostException extends LocalizedException
{
}
