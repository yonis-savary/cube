<?php

namespace Cube\Queue\Drivers;

use Cube\Data\Bunch;
use Cube\Env\Storage;
use Cube\Queue\QueuedItem;

class LocalDiskQueueDriver extends BasicQueueDriver
{
    protected function getStorage(): Storage
    {
        return Storage::getInstance()->child('Queues')->child($this->identifier);
    }

    /**
     * @return ?string Path of the locked file, `null` when another worker won the race
     */
    protected static function lockFile(string $file): ?string
    {
        $dir = dirname($file);
        $basename = basename($file);
        $newPath = "{$dir}/#{$basename}";

        return @rename($file, $newPath)
            ? $newPath
            : null;
    }

    public function next(): ?QueuedItem
    {
        $storage = $this->getStorage();

        $toProcess = Bunch::wrap($storage->files())
            ->first(fn ($file) => !(basename($file) |> str_starts_with(?, '#')))
        ;

        if (!$toProcess) {
            return null;
        }

        // Files are named after the microsecond they become available at, and listed in that order
        $isDue = (int) basename($toProcess) <= (int) (microtime(true) * 1_000_000);
        if (!$isDue)
            return null;
        if (!$locked = self::lockFile($toProcess)) {
            return null;
        }

        $content = file_get_contents($locked);
        unlink($locked);

        if ('' === $content)
            return null;
        return QueuedItem::fromStored(unserialize($content));
    }

    public function flush(): void
    {
        Bunch::wrap($this->getStorage()->files())
            ->forEach(fn ($file) => unlink($file))
        ;
    }

    public function push(QueuedItem $item): void
    {
        $storage = $this->getStorage();
        $name = sprintf(
            '%020d-%s',
            (int) ($item->availableAt * 1_000_000),
            random_bytes(8) |> bin2hex(...)
        );

        // Written under a locked name first : a worker must never read a file still being written
        $storage->write("#{$name}", serialize($item));
        rename($storage->path("#{$name}"), $storage->path($name));
    }
}
