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
 * Another payment attempt holds the quote
 */
class AttemptInProgressException extends LocalizedException
{
}
