<?php

namespace Cube\Queue;

use Cube\Core\Injector;
use Cube\Data\Database\Database;
use Cube\Data\Database\DatabaseConfiguration;
use Cube\Env\Logger\HasLogger;
use Cube\Env\Logger\Logger;
use Cube\Queue\Drivers\LocalDiskQueueDriver;
use Cube\Queue\Drivers\QueueDriver;
use Cube\Queue\Exceptions\RetryLater;
use Throwable;

/**
 * Abstract Class to implement Queueing system.
 *
 * How to implements:
 * - Item processor : `public function __invoke($customArgs, $customArgs...)`
 * - Set storage type : `protected function getDriver(): QueueDriver` (local disk by default)
 *
 * Basic interactions
 * - Push items (static) : `YourQueueClass::queue($customArgs, $customArgs)`
 * - Push items : `$yourQueue->push($customArgs, $customArgs)`
 * - Push items available later : `YourQueueClass::queueIn($seconds, ...)`, `$yourQueue->pushIn($seconds, ...)`
 * - Launch `php do cube:queue --queue=App\Queues\YourQueueClass`
 *
 * Advanced interactions
 * - Retry the item being processed later : `throw new RetryLater($seconds)` from `__invoke`
 * - Define error behavior: `protected function onError(Throwable $thrown, array $args): bool|float`
 * - Read the attempt being processed : `$this->attempt()`, from `__invoke` or `onError`
 * - Flush `php do cube:queue --queue=App\Queues\YourQueueClass --flush`
 * - Clear the queue : `$yourQueue->flush()`
 * - Process one element : `$yourQueue->processNext()` (`false` when there was nothing to do)
 * - Manually launch the queue : `loop(?Logger $attachedLogger=null)`
 * - Ask a running loop to leave : `$yourQueue->stop()`, or send it SIGTERM/SIGINT
 */
abstract class Queue
{
    use HasLogger;

    protected QueueDriver $driver;
    protected bool $initialized = false;
    protected bool $shouldStop = false;
    protected ?QueuedItem $currentItem = null;

    final public static function getIdentifier(): string
    {
        return md5(static::class);
    }

    public static function queue(mixed ...$args): void
    {
        $instance = Injector::getInstance()->instanciate(static::class);
        $instance->push(...$args);
    }

    public static function queueIn(float $seconds, mixed ...$args): void
    {
        $instance = Injector::getInstance()->instanciate(static::class);
        $instance->pushIn($seconds, ...$args);
    }

    protected function initialize(): void
    {
        if ($this->initialized)
            return;
        $this->initialized = true;
        $this->driver = $this->getDriver();
        $this->driver->setIdentifier(static::getIdentifier());
        $this->logger = $this->getLogger();
    }

    protected function assertIsCallable(): void
    {
        if (!method_exists($this, '__invoke'))
            throw new \RuntimeException('__invoke method must be instanciated on class');
    }

    protected function getDriver(): QueueDriver
    {
        return new LocalDiskQueueDriver();
    }

    /**
     * This method shall be called when a exception is raised
     * when processing a queue item.
     *
     * @return bool|float `true` retries the item right away, a number of seconds retries it after that delay, `false` drops it
     */
    protected function onError(\Throwable $thrown, array $args): bool|float
    {
        return false;
    }

    protected function attempt(): int
    {
        return $this->currentItem->attempt ?? 1;
    }

    public function flush(): void
    {
        $this->initialize();
        $this->driver->flush();
    }

    /**
     * @param mixed ...$args Arguments that shall be passed to `__invoke` when processing the item
     */
    public function push(mixed ...$args): void
    {
        $this->initialize();
        $this->driver->push(new QueuedItem($args));
    }

    public function pushIn(float $seconds, mixed ...$args): void
    {
        $this->initialize();
        $this->driver->push(new QueuedItem($args, availableAt: microtime(true) + $seconds));
    }

    /**
     * @return bool `true` when an item was processed, `false` otherwise
     */
    public function processNext(): bool
    {
        $this->initialize();

        if (null === $item = $this->driver->next()) {
            return false;
        }

        $this->currentItem = $item;

        try {
            return ($this)(...$item->args) ?? true;
        } catch (RetryLater $retry) {
            $this->info('Retrying an item in {delay} seconds, as it asked', ['delay' => $retry->delay]);
            $this->driver->push($item->toNextAttempt($retry->delay));

            return false;
        } catch (\Throwable $thrown) {
            $this->warning('Caught an exception while processing an item');
            $this->error($thrown->getMessage().' '.$thrown->getFile().'@'.$thrown->getLine());

            $retryIn = $this->onError($thrown, $item->args);
            if (false !== $retryIn)
                $this->driver->push($item->toNextAttempt(true === $retryIn ? 0 : $retryIn));

            return false;
        } finally {
            $this->currentItem = null;
        }
    }

    public function stop(): void
    {
        $this->shouldStop = true;
    }

    public function loop(?Logger $attachedLogger = null): void
    {
        $this->initialize();
        $this->assertIsCallable();

        if ($attachedLogger)
            $this->logger->attach($attachedLogger);

        $this->shouldStop = false;
        $this->listenToStopSignals();

        $this->logger->info('Starting queue '.static::class.' ('.date('Y-m-d H:i:s').')');

        $keepAliveInterval = DatabaseConfiguration::resolve()->keepAliveInterval;
        $lastKeepAlive = time();

        try {
            $this->logger->asGlobalInstance(function () use ($keepAliveInterval, &$lastKeepAlive) {
                while (!$this->shouldStop) {
                    if ($keepAliveInterval && time() - $lastKeepAlive >= $keepAliveInterval) {
                        $lastKeepAlive = time();
                        $this->keepDatabaseAlive();
                    }

                    if (!$this->processNext())
                        usleep(1000 * 50);
                }
            });
        } finally {
            $this->releaseStopSignals();
        }

        $this->logger->info('Stopped queue '.static::class.' ('.date('Y-m-d H:i:s').')');
    }

    protected function keepDatabaseAlive(): void
    {
        // A queue that never touched the database has no connection to keep : opening one would be a side effect
        if (Database::hasInstance())
            Database::getInstance()->keepAlive($this->logger);
    }

    /**
     * @return int[] Signals to handle
     */
    protected function stopSignals(): array
    {
        return [SIGTERM, SIGINT];
    }

    protected function listenToStopSignals(): void
    {
        if (!function_exists('pcntl_async_signals'))
            return;
        pcntl_async_signals(true);

        foreach ($this->stopSignals() as $signal)
            pcntl_signal($signal, fn () => $this->stop());
    }

    protected function releaseStopSignals(): void
    {
        if (!function_exists('pcntl_signal'))
            return;
        foreach ($this->stopSignals() as $signal)
            pcntl_signal($signal, SIG_DFL);
    }
}
