<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Model\Attempt;

/**
 * The attempt whose payment request is being built in this request
 *
 * Set by the place-order service only around the gateway's payment request, so that the metadata plugin on
 * ApiHandlerService::getBaseMetadata() can add the attempt key to requests the gateway's method classes build.
 */
class AttemptContext
{
    /**
     * @var string|null
     */
    private ?string $attemptKey = null;

    /**
     * Run a callable with an attempt key as the current one
     *
     * @param string $attemptKey
     * @param callable $callable
     * @return mixed
     */
    public function run(string $attemptKey, callable $callable): mixed
    {
        $previous = $this->attemptKey;
        $this->attemptKey = $attemptKey !== '' ? $attemptKey : null;

        try {
            return $callable();
        } finally {
            $this->attemptKey = $previous;
        }
    }

    /**
     * Get the current attempt key
     *
     * @return string|null
     */
    public function getAttemptKey(): ?string
    {
        return $this->attemptKey;
    }
}
