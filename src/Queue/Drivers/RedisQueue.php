<?php

namespace Cube\Queue\Drivers;

use Cube\Env\Logger\Logger;
use Cube\Queue\QueuedItem;
use Cube\Utils\SignedPayload;

use function Cube\env;

class RedisQueue extends BasicQueueDriver
{
    protected const BLOCKING_TIMEOUT = 1;

    // Moves the due delayed items to the list in one step : two workers never promote the same item
    protected const PROMOTE_DUE_ITEMS = <<<'LUA'
        local due = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', ARGV[1], 'LIMIT', 0, 100)
        for _, item in ipairs(due) do
            redis.call('ZREM', KEYS[1], item)
            redis.call('RPUSH', KEYS[2], item)
        end
        return #due
        LUA;

    protected \Redis $connection;
    protected string $host;
    protected int $port;
    protected ?string $password;

    public function __construct(
        ?string $host = null,
        int $port = 6379,
        #[\SensitiveParameter]
        ?string $password = null
    ) {
        $host ??= env('QUEUE_REDIS_HOST', 'redis');
        if (!$host)
            throw new \InvalidArgumentException('$host parameter is needed (can also be configured through env QUEUE_REDIS_HOST)');

        $this->host = $host;
        $this->port = $port;
        $this->password = $password ?? (env('QUEUE_REDIS_PASSWORD') ?: null);
        $this->connection = new \Redis();
        $this->reconnect();
    }

    protected function reconnect(): void
    {
        $host = $this->host;
        $port = $this->port;

        if (!$this->connection->connect($host, $port))
            throw new \RuntimeException("Could not connect to redis service {$host}:{$port}");

        if ($this->password && !$this->authenticate())
            throw new \RuntimeException("Redis service {$host}:{$port} refused the password");
    }

    protected function tryToReconnect(): void
    {
        try {
            $this->reconnect();
        } catch (\RedisException|\RuntimeException $exception) {
            Logger::getInstance()->warning('Could not reconnect queue [{queue}] to redis : {message}', [
                'queue' => $this->identifier,
                'message' => $exception->getMessage(),
            ]);
            sleep(self::BLOCKING_TIMEOUT);
        }
    }

    protected function authenticate(): bool
    {
        try {
            return $this->connection->auth($this->password);
        } catch (\RedisException) {
            return false;
        }
    }

    protected function getDelayedKey(): string
    {
        return "{$this->identifier}:delayed";
    }

    public function flush(): void
    {
        $this->connection->del($this->identifier, $this->getDelayedKey());
    }

    public function push(QueuedItem $item): void
    {
        $payload = SignedPayload::sign(serialize($item));

        if (!$item->isDue()) {
            $this->connection->zAdd($this->getDelayedKey(), $item->availableAt, $payload);
            return;
        }

        $this->connection->rPush($this->identifier, $payload);
    }

    public function next(): ?QueuedItem
    {
        try {
            $this->connection->eval(self::PROMOTE_DUE_ITEMS, [$this->getDelayedKey(), $this->identifier, microtime(true)], 2);
            $result = $this->connection->blPop($this->identifier, $this->getBlockingTimeout());
        } catch (\RedisException) {
            $this->tryToReconnect();

            return null;
        }

        if (!$result)
            return null;
        if (null === $payload = SignedPayload::verify($result[1])) {
            Logger::getInstance()->warning('Dropped a job with an invalid signature from queue [{queue}]', ['queue' => $this->identifier]);
            return null;
        }

        return QueuedItem::fromStored(unserialize($payload));
    }

    // Blocks no longer than until the next delayed item is due, which only a later call promotes
    protected function getBlockingTimeout(): float
    {
        $next = $this->connection->zRange($this->getDelayedKey(), 0, 0, ['withscores' => true]);
        if (!$next)
            return self::BLOCKING_TIMEOUT;
        return max(0.01, min(self::BLOCKING_TIMEOUT, reset($next) - microtime(true)));
    }
}
