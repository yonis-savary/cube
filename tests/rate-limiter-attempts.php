<?php

use Cube\Env\Cache;
use Cube\Env\Cache\CacheConfiguration;
use Cube\Env\Cache\LocalDiskCache\LocalDiskCache;
use Cube\Env\Cache\RedisCache\RedisCache;
use Cube\Env\Storage;
use Cube\Tests\Units\Security\Classes\FakeClock;
use Cube\Tests\Units\Security\Classes\TenPerMinuteRateLimiter;

require __DIR__.'/bootstrap.php';

[, $driver, $cacheName, $attempts] = $argv;

$cacheDriver = 'redis' === $driver
    ? new RedisCache($cacheName, '127.0.0.1', 6379)
    : new LocalDiskCache(Storage::getInstance()->child($cacheName));

$limiter = new TenPerMinuteRateLimiter(new Cache(new CacheConfiguration($cacheDriver)), new FakeClock());

$allowed = 0;
for ($i = 0; $i < (int) $attempts; ++$i)
    $allowed += (int) $limiter->attempt('shared-key')->allowed;

echo $allowed;
