<?php

namespace Cube\Tests\Units\Queue\Classes;

use Cube\Env\Logger\Logger;
use Cube\Env\Logger\NullLogger;
use Cube\Queue\Drivers\QueueDriver;
use Cube\Queue\Exceptions\RetryLater;
use Cube\Queue\Queue;

class RetryingQueue extends Queue
{
    /** @var int[] */
    public array $seenAttempts = [];

    public function __construct(
        protected QueueDriver $outerDriver,
        protected int $succeedsAtAttempt = 2,
        protected float $retryDelay = 0.2,
    ) {}

    public function getLogger(): Logger
    {
        return new NullLogger();
    }

    public function __invoke(string $value)
    {
        $this->seenAttempts[] = $this->attempt();

        if ($this->attempt() < $this->succeedsAtAttempt)
            throw new RetryLater($this->retryDelay);
    }

    protected function getDriver(): QueueDriver
    {
        return $this->outerDriver;
    }
}
