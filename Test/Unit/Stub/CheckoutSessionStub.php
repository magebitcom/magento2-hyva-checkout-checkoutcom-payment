<?php
/**
 * @copyright Copyright (c) 2025 Magebit, Ltd. (https://magebit.com/)
 * @author    Magebit <info@magebit.com>
 * @license   MIT
 */

declare(strict_types=1);

namespace Magebit\CheckoutComPayment\Test\Unit\Stub;

use Magento\Checkout\Model\Session;

/**
 * Checkout session kept in memory: the magic get/set/uns/has calls work on an array
 */
class CheckoutSessionStub extends Session
{
    /**
     * @var array
     */
    public array $values = [];

    /**
     * @var mixed
     */
    public $replacedQuote = null;

    /**
     * @var int
     */
    public int $restoreQuoteCalls = 0;

    /**
     * @param array $values
     */
    public function __construct(array $values = []) // phpcs:ignore
    {
        $this->values = $values;
    }

    /**
     * @inheritDoc
     */
    public function getData($key = '', $clear = false)
    {
        return $key === '' ? $this->values : ($this->values[$key] ?? null);
    }

    /**
     * @inheritDoc
     */
    public function replaceQuote($quote)
    {
        $this->replacedQuote = $quote;
        $this->values['quote_id'] = $quote->getId();

        return $this;
    }

    /**
     * @var int
     */
    public int $clearQuoteCalls = 0;

    /**
     * When set, clearQuote() throws it, as the real session can while loading the quote or dispatching its event
     *
     * @var \Throwable|null
     */
    public ?\Throwable $clearQuoteFailure = null;

    /**
     * @inheritDoc
     */
    public function getQuoteId()
    {
        return $this->values['quote_id'] ?? null;
    }

    /**
     * @inheritDoc
     */
    public function setQuoteId($quoteId)
    {
        $this->values['quote_id'] = $quoteId;
    }

    /**
     * @inheritDoc
     */
    public function clearQuote()
    {
        $this->clearQuoteCalls++;
        if ($this->clearQuoteFailure !== null) {
            throw $this->clearQuoteFailure;
        }
        $this->values['quote_id'] = null;

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function restoreQuote()
    {
        $this->restoreQuoteCalls++;

        return true;
    }

    /**
     * @inheritDoc
     */
    public function __call($method, $args)
    {
        if ($method === 'setData') {
            $this->values[$args[0]] = $args[1] ?? null;
            return $this;
        }

        if ($method === 'unsetData') {
            unset($this->values[$args[0]]);
            return $this;
        }

        $key = strtolower(preg_replace('/(.)([A-Z])/', '$1_$2', substr($method, 3)));

        switch (substr($method, 0, 3)) {
            case 'get':
                return $this->values[$key] ?? null;
            case 'set':
                $this->values[$key] = $args[0] ?? null;
                return $this;
            case 'uns':
                unset($this->values[$key]);
                return $this;
            case 'has':
                return isset($this->values[$key]);
        }

        throw new \BadMethodCallException($method);
    }
}
