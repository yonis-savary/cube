<?php

namespace Cube\Data\Database;

/**
 * @template TValue
 */
class TransactionResult
{
    public readonly bool $isSuccessful;

    /**
     * @param ?TValue $value
     */
    private function __construct(
        public readonly mixed $value,
        public readonly ?\Throwable $exception
    ) {
        $this->isSuccessful = null === $exception;
    }

    /**
     * @template TSuccess
     *
     * @param TSuccess $value
     *
     * @return self<TSuccess>
     */
    public static function success(mixed $value): self
    {
        return new self($value, null);
    }

    /**
     * @return self<never>
     */
    public static function failure(\Throwable $exception): self
    {
        return new self(null, $exception);
    }

    /**
     * @template TReturn
     *
     * @param callable():TReturn $transaction
     *
     * @return self<TReturn>
     */
    public static function fromCallback(callable $transaction): self
    {
        try {
            return self::success($transaction());
        } catch (\Throwable $thrown) {
            return self::failure($thrown);
        }
    }
}
