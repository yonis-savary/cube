<?php

namespace Cube\Queue\Exceptions;

class RetryLater extends \RuntimeException
{
    public function __construct(
        public readonly float $delay = 0,
    ) {
        parent::__construct("The item asked to be retried in {$delay} seconds");
    }
}
