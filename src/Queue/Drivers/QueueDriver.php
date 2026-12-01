<?php

namespace Cube\Queue\Drivers;

use Cube\Queue\QueuedItem;

interface QueueDriver
{
    public function setIdentifier(string $identifier): void;

    /** Never blocks, and only gives an item whose `availableAt` has passed */
    public function next(): ?QueuedItem;

    public function flush(): void;

    public function push(QueuedItem $item): void;
}
