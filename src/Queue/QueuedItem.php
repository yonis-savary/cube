<?php

namespace Cube\Queue;

class QueuedItem
{
    public readonly float $availableAt;

    /**
     * @param array<mixed> $args
     */
    public function __construct(
        public readonly array $args,
        public readonly int $attempt = 1,
        ?float $availableAt = null,
    ) {
        $this->availableAt = $availableAt ?? microtime(true);
    }

    public static function fromStored(mixed $stored): ?self
    {
        return match (true) {
            $stored instanceof self => $stored,
            is_array($stored) => new self($stored),
            default => null,
        };
    }

    public function toNextAttempt(float $delay = 0): self
    {
        return new self($this->args, $this->attempt + 1, microtime(true) + $delay);
    }

    public function isDue(?float $now = null): bool
    {
        $now ??= microtime(true);

        return $this->availableAt <= $now;
    }
}
